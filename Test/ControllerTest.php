<?php
namespace Kanboard\Plugin\Kin\Test;

use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Kin\Controller\KinController;
use Kanboard\Plugin\Kin\Model\Contacts;
use Kanboard\Plugin\Kin\Plugin;
use KanboardTests\units\Base;

final class ControllerTest extends Base
{
    private Contacts $book;
    private int $owner;
    private int $id;
    private string $today;
    private const PERSON = [
        'name' => 'Rae', 'phone' => '555-0101', 'email' => 'rae@example.test',
        'birthday' => '', 'occasion' => '', 'special_day' => '', 'weeks' => '2', 'next_day' => '2020-01-01',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        (new Plugin($this->container))->initialize();
        (new SchemaHandler($this->container))->loadSchema('Kin');
        $users = $this->container['userModel'];
        $this->owner = $users->create(['username'=>'owner', 'timezone'=>'America/New_York', 'role'=>Role::APP_USER]);
        $this->container['userSession']->initialize($users->getById($this->owner));
        $this->book = $this->container['kinContacts'];
        $this->id = $this->book->add(self::PERSON, bin2hex(random_bytes(16)));
        $this->today = $this->book->today();
    }

    /** Runs one action and returns [body, redirect query or null]. PHP warnings fail the test. */
    private function call(string $action, array $query = [], ?array $post = null): array
    {
        if ($post !== null) {
            $post['csrf_token'] = $this->container['token']->getCSRFToken();
        }
        $this->container['request'] = new Request($this->container, [
            'REQUEST_METHOD' => $post === null ? 'GET' : 'POST',
            'SCRIPT_NAME' => '/index.php', 'PHP_SELF' => '/index.php',
        ], $query + ['plugin'=>'Kin'], $post ?? []);
        $this->container['response'] = $response = new class ($this->container) extends Response {
            public string $body = '';
            public ?string $location = null;
            public function withBody($body) { $this->body = $body; return parent::withBody($body); }
            public function withHeader($header, $value)
            {
                if ($header === 'Location') {
                    $this->location = $value;
                }
                return parent::withHeader($header, $value);
            }
            public function send() {}
        };
        set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
            if ($level & (E_DEPRECATED | E_USER_DEPRECATED)) {
                return true;
            }
            throw new \ErrorException($message, 0, $level, $file, $line);
        });
        try {
            (new KinController($this->container))->$action();
        } finally {
            restore_error_handler();
        }
        $target = null;
        if ($response->location !== null) {
            parse_str((string) parse_url(html_entity_decode($response->location), PHP_URL_QUERY), $target);
        }
        return [$response->body, $target];
    }

    private function flash(string $type): string
    {
        return $this->container['flash']->getMessage($type);
    }

    private function post(array $form): array
    {
        return $this->call('update', [], $form);
    }

    public function testQuickLogOffersUndoOnTheList(): void
    {
        [$body, $target] = $this->post(['id'=>(string)$this->id, 'revision'=>'1', 'day'=>$this->today, 'intent'=>'quick']);
        self::assertSame('', $body);
        self::assertSame(['controller'=>'KinController', 'action'=>'index', 'plugin'=>'Kin', 'logged'=>(string)$this->id], $target);
        self::assertSame('', $this->flash('failure'));
        self::assertCount(1, $this->book->history($this->id));
        [$list] = $this->call('index', ['logged'=>(string)$this->id]);
        self::assertStringContainsString('Call with Rae logged.', $list);
        self::assertMatchesRegularExpression('~<div class="kin-undo[^"]*" role="status">.*name="revision" value="2".*'
            .'name="from" value="list".*name="intent" value="undo"~s', $list);
        // Without the marker, or once the last write is no longer that log, there is no list Undo.
        self::assertStringNotContainsString('kin-undo', $this->call('index')[0]);
        [$body, $target] = $this->post(['id'=>(string)$this->id, 'revision'=>'2', 'from'=>'list', 'intent'=>'undo']);
        self::assertSame(['controller'=>'KinController', 'action'=>'index', 'plugin'=>'Kin'], $target);
        self::assertSame('Undone. The previous follow-up day is back.', $this->flash('success'));
        self::assertSame('2020-01-01', $this->book->person($this->id)['next_day']);
        self::assertCount(0, $this->book->history($this->id));
        self::assertStringNotContainsString('kin-undo', $this->call('index', ['logged'=>(string)$this->id])[0]);
    }

    public function testDoubleSubmitIsANeutralSuccess(): void
    {
        $quick = ['id'=>(string)$this->id, 'revision'=>'1', 'day'=>$this->today, 'intent'=>'quick'];
        $this->post($quick);
        [, $target] = $this->post($quick);
        self::assertSame((string)$this->id, $target['logged']);
        self::assertSame('', $this->flash('failure'));
        self::assertSame('Already saved. Nothing was logged twice.', $this->flash('success'));
        self::assertCount(1, $this->book->history($this->id));

        $log = ['id'=>(string)$this->id, 'revision'=>'2', 'day'=>'2024-05-05', 'kind'=>'Visit',
            'note'=>'Brought soup', 'next_day'=>'', 'intent'=>'log'];
        [, $target] = $this->post($log);
        self::assertSame((string)$this->id, $target['contact']);
        self::assertSame('Interaction saved.', $this->flash('success'));
        [$body, $target] = $this->post($log);
        self::assertSame('', $body);
        self::assertSame((string)$this->id, $target['contact']);
        self::assertSame('', $this->flash('failure'));
        self::assertSame('Already saved. Nothing was logged twice.', $this->flash('success'));
        self::assertCount(2, $this->book->history($this->id));

        $edit = ['id'=>(string)$this->id, 'revision'=>'3', 'intent'=>'edit', 'weeks'=>'6'] + self::PERSON;
        $this->post($edit);
        self::assertSame('Contact saved.', $this->flash('success'));
        [$body] = $this->post($edit);
        self::assertSame('', $body);
        self::assertSame('Those changes were already saved.', $this->flash('success'));
    }

    public function testRedirectTargetsAndWording(): void
    {
        [, $target] = $this->post(['intent'=>'add', 'key'=>bin2hex(random_bytes(16)), 'name'=>'Ellis'] + self::PERSON);
        self::assertSame(['controller'=>'KinController', 'action'=>'index', 'plugin'=>'Kin'], $target);
        self::assertSame('Contact added.', $this->flash('success'));
        [, $target] = $this->post(['id'=>(string)$this->id, 'revision'=>'1', 'intent'=>'edit', 'phone'=>'555-0199'] + self::PERSON);
        self::assertSame((string)$this->id, $target['contact']);
        self::assertSame('555-0199', $this->book->person($this->id)['phone']);
        // A stale quick call has nothing typed to keep: list plus the refresh hint.
        [, $target] = $this->post(['id'=>(string)$this->id, 'revision'=>'1', 'day'=>$this->today, 'intent'=>'quick']);
        self::assertSame(['controller'=>'KinController', 'action'=>'index', 'plugin'=>'Kin'], $target);
        self::assertSame('The contact or day has changed. Review the refreshed list.', $this->flash('failure'));
        $project = $this->container['projectModel']->create(['name'=>'Errands']);
        $this->container['projectUserRoleModel']->addUser($project, $this->owner, Role::PROJECT_MEMBER);
        [$page] = $this->call('index', ['contact'=>(string)$this->id]);
        self::assertStringContainsString('Errands › Backlog', $page);
        [, $target] = $this->post(['id'=>(string)$this->id, 'revision'=>'2', 'project'=>(string)$project,
            'title'=>'Follow up', 'intent'=>'task']);
        self::assertSame('TaskViewController', $target['controller']);
        self::assertSame((string)$project, $target['project_id']);
        [, $target] = $this->post(['id'=>(string)$this->id, 'revision'=>'3', 'intent'=>'delete']);
        self::assertSame(['controller'=>'KinController', 'action'=>'index', 'plugin'=>'Kin'], $target);
        self::assertSame('Contact deleted.', $this->flash('success'));
        self::assertSame([], $this->book->person($this->id));
    }

    public function testRejectedContactKeepsWhatWasTyped(): void
    {
        $key = bin2hex(random_bytes(16));
        [$body, $target] = $this->post(['intent'=>'add', 'key'=>$key, 'name'=>'   ', 'phone'=>'555-0177',
            'email'=>'kit@example', 'occasion'=>'Met at <camp>', 'special_day'=>'2019-07-04'] + self::PERSON);
        self::assertNull($target);
        self::assertSame('', $this->flash('failure'));
        self::assertMatchesRegularExpression('~<details class="kin-add" open>~', $body);
        self::assertStringContainsString('value="555-0177"', $body);
        self::assertStringContainsString('value="kit@example"', $body);
        self::assertStringContainsString('value="Met at &lt;camp&gt;"', $body);
        self::assertStringContainsString('value="'.$key.'"', $body);
        self::assertStringContainsString('Enter a name.', $body);
        self::assertStringContainsString('Enter a valid email address or leave it blank.', $body);
        self::assertMatchesRegularExpression('~name="name"[^>]*aria-invalid="true"~', $body);
        self::assertCount(1, $this->book->people());

        // Edit with a bad email re-renders the person page, editor open, current revision.
        [$body, $target] = $this->post(['id'=>(string)$this->id, 'revision'=>'1', 'intent'=>'edit',
            'email'=>'rae at home', 'phone'=>'555-0142'] + self::PERSON);
        self::assertNull($target);
        self::assertMatchesRegularExpression('~<details class="kin-edit" open>~', $body);
        self::assertStringContainsString('value="rae at home"', $body);
        self::assertStringContainsString('value="555-0142"', $body);
        self::assertSame('555-0101', $this->book->person($this->id)['phone']);

        // Edit after another tab logged a call: keep the edit and offer the current revision.
        $this->book->log($this->id, 1, $this->today, 'Call', '', '', true);
        [$body, $target] = $this->post(['id'=>(string)$this->id, 'revision'=>'1', 'intent'=>'edit', 'phone'=>'555-0142'] + self::PERSON);
        self::assertNull($target);
        self::assertStringContainsString('changed since the page opened', $body);
        self::assertMatchesRegularExpression('~class="kin-editor.*?name="revision" value="2"~s', $body);
        self::assertStringContainsString('value="555-0142"', $body);
    }

    public function testStaleNoteIsKeptAndSavesOnTheNextClick(): void
    {
        $note = "Ask about the move\nand the new <job> & dog";
        // Another tab logs a call first.
        $this->post(['id'=>(string)$this->id, 'revision'=>'1', 'day'=>$this->today, 'intent'=>'quick']);
        $form = ['id'=>(string)$this->id, 'revision'=>'1', 'day'=>'2024-06-01', 'kind'=>'Visit',
            'note'=>$note, 'next_day'=>'', 'intent'=>'log'];
        [$body, $target] = $this->post($form);
        self::assertNull($target);
        self::assertSame('', $this->flash('failure'));
        self::assertStringContainsString('Your entry is still here', $body);
        self::assertStringContainsString(htmlspecialchars($note, ENT_QUOTES).'</textarea>', $body);
        self::assertStringContainsString('<option value="Visit" selected>', $body);
        self::assertStringContainsString('value="2024-06-01"', $body);
        self::assertMatchesRegularExpression('~class="kin-grid kin-log".*?name="revision" value="2"~s', $body);
        self::assertCount(1, $this->book->history($this->id));
        [, $target] = $this->post(['revision'=>'2'] + $form);
        self::assertSame((string)$this->id, $target['contact']);
        self::assertSame($note, $this->book->history($this->id)[1]['note']);
        foreach ([$target] as $query) {
            self::assertStringNotContainsString('move', http_build_query($query));
        }
    }

    public function testLogFieldErrorsKeepTheNote(): void
    {
        [$body, $target] = $this->post(['id'=>(string)$this->id, 'revision'=>'1', 'day'=>'2024-06-01', 'kind'=>'Call',
            'note'=>'Long chat', 'next_day'=>'2024-06-01', 'intent'=>'log']);
        self::assertNull($target);
        self::assertStringContainsString('Long chat</textarea>', $body);
        self::assertStringContainsString('Choose a day after the interaction.', $body);
        self::assertMatchesRegularExpression('~name="next_day"[^>]*aria-invalid="true"~', $body);
        self::assertSame(1, $this->book->person($this->id)['revision']);
    }

    public function testTaskTitleErrorKeepsTheChoice(): void
    {
        $project = $this->container['projectModel']->create(['name'=>'Errands']);
        $this->container['projectUserRoleModel']->addUser($project, $this->owner, Role::PROJECT_MEMBER);
        [$body, $target] = $this->post(['id'=>(string)$this->id, 'revision'=>'1', 'project'=>(string)$project,
            'title'=>str_repeat('x', 121), 'intent'=>'task']);
        self::assertNull($target);
        self::assertMatchesRegularExpression('~<details class="kin-task kin-box" open>~', $body);
        self::assertStringContainsString('Keep the title to 120 characters.', $body);
        self::assertStringContainsString('<option value="'.$project.'" selected>', $body);
        self::assertSame(1, $this->book->person($this->id)['revision']);
        self::assertSame(0, $this->container['db']->table('tasks')->count());
    }
}

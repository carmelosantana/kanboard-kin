<?php
namespace Kanboard\Plugin\Kin\Test;

use DateTimeImmutable;
use JsonRPC\Exception\AccessDeniedException;
use JsonRPC\Server;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Model\ColumnRestrictionModel;
use Kanboard\Model\ProjectRoleRestrictionModel;
use Kanboard\Plugin\Kin\Controller\KinController;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Kin\Api\Procedure;
use Kanboard\Plugin\Kin\Model\Contacts;
use Kanboard\Plugin\Kin\Plugin;
use KanboardTests\units\Base;

final class ContactsTest extends Base
{
    private Contacts $book;
    private int $owner;
    private int $id;
    private const KEY = 'abcdef0123456789abcdef0123456789';
    private const PERSON = [
        'name' => ' Rae ', 'phone' => '555-0101', 'email' => 'rae@example.test',
        'birthday' => '2000-02-29', 'occasion' => 'First hike', 'special_day' => '2010-03-04',
        'weeks' => '2', 'next_day' => '2020-01-01',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->container['api'] = new class extends Server {
            public bool $global = false;
            public function getUsername(): string { return $this->global ? 'jsonrpc' : 'owner'; }
        };
        (new Plugin($this->container))->initialize();
        (new SchemaHandler($this->container))->loadSchema('Kin');
        $users = $this->container['userModel'];
        $this->owner = $users->create(['username'=>'owner', 'timezone'=>'America/New_York', 'role'=>Role::APP_USER]);
        $this->container['userSession']->initialize($users->getById($this->owner));
        $this->book = $this->container['kinContacts'];
        $this->id = $this->book->add(self::PERSON, self::KEY);
        self::assertGreaterThan(0, $this->id);
    }

    public function testDatesAndCreation(): void
    {
        $b = $this->book;
        self::assertSame($this->id, $b->add(self::PERSON, self::KEY));
        self::assertCount(1, $b->people());
        self::assertSame('Rae', $b->person($this->id)['name']);
        self::assertSame('2026-03-08', $b->today(new DateTimeImmutable('2026-03-09T03:59:59Z')));
        self::assertSame('2026-03-09', $b->today(new DateTimeImmutable('2026-03-09T04:00:00Z')));
        self::assertSame(['2027-02-28','2027-03-04'], array_column($b->dates($b->people(), '2027-02-27'), 'day'));
        self::assertSame('2028-02-29', $b->dates($b->people(), '2028-02-29')[0]['day']);
        self::assertSame([], $b->dates($b->people(), '2028-03-05'));
        foreach (['name'=>' ', 'phone'=>str_repeat('a',61), 'email'=>'oops', 'birthday'=>'2025-02-29',
                  'special_day'=>'', 'occasion'=>'', 'weeks'=>'53', 'next_day'=>'2029-04-31'] as $field=>$bad) {
            self::assertFalse($b->edit($this->id, 1, [$field=>$bad] + self::PERSON));
        }
        self::assertTrue($b->edit($this->id, 1, ['weeks'=>'1','special_day'=>'2021-01-03'] + self::PERSON));
        self::assertFalse($b->edit($this->id, 1, self::PERSON));
        self::assertSame('2027-01-03', $b->dates($b->people(), '2026-12-28')[0]['day']);
        self::assertSame(1, $b->person($this->id)['weeks']);
    }

    public function testTimelineAndUndo(): void
    {
        $b = $this->book;
        $id = $this->id;
        self::assertFalse($b->log($id, 1, '2024-02-29', 'Call', '', '', true));
        self::assertFalse($b->log($id, 1, '2999-02-28', 'Call'));
        self::assertFalse($b->log($id, 1, '2024-02-29', 'Other'));
        self::assertFalse($b->log($id, 1, '2024-02-29', 'Call', '', '2024-02-29'));
        self::assertTrue($b->log($id, 1, '2024-02-29', 'Call', 'Art class'));
        self::assertFalse($b->log($id, 1, '2024-02-29', 'Call', 'Art class'));
        self::assertSame('2024-03-14', $b->person($id)['next_day']);
        self::assertTrue($b->log($id, 2, '2024-03-01', 'Message', 'Picnic', '2024-05-01'));
        self::assertTrue($b->log($id, 3, '2024-01-01', 'Visit'));
        self::assertSame('2024-05-01', $b->person($id)['next_day']);
        self::assertSame(['Picnic','Art class',''], array_column($b->history($id), 'note'));
        self::assertSame('2024-03-01', $b->people()[0]['last_day']);
        // Same past day as the latest entry: not newer, so the schedule stays.
        self::assertTrue($b->log($id, 4, '2024-03-01', 'Call'));
        self::assertSame('2024-05-01', $b->person($id)['next_day']);
        self::assertFalse($b->undo($id, 4));
        self::assertTrue($b->undo($id, 5));
        self::assertFalse($b->undo($id, 5));
        self::assertSame('2024-05-01', $b->person($id)['next_day']);
        self::assertCount(3, $b->history($id));
    }

    public function testBackfillNeverPullsTheScheduleEarlier(): void
    {
        $b = $this->book;
        $today = $b->today();
        $shift = fn (string $days) => (new DateTimeImmutable($today))->modify($days)->format('Y-m-d');
        $id = $b->add(['name'=>'Noor', 'next_day'=>$shift('+30 days')] + self::PERSON, bin2hex(random_bytes(16)));
        // First entry, months ago: the form promises older entries keep the schedule.
        self::assertTrue($b->log($id, 1, '2020-01-01', 'Visit'));
        self::assertSame($shift('+30 days'), $b->person($id)['next_day']);
        // Newest but past, interval lands before the current date: still no move earlier.
        self::assertTrue($b->log($id, 2, $shift('-1 day'), 'Message'));
        self::assertSame($shift('+30 days'), $b->person($id)['next_day']);
        // Undo of a backfill restores the same day and drops only that entry.
        self::assertTrue($b->undo($id, 3));
        self::assertSame($shift('+30 days'), $b->person($id)['next_day']);
        self::assertCount(1, $b->history($id));
        // An explicit day on the newest entry is a deliberate choice and wins.
        self::assertTrue($b->log($id, 4, $shift('-1 day'), 'Message', '', $shift('+5 days')));
        self::assertSame($shift('+5 days'), $b->person($id)['next_day']);
        // Today always starts a new interval.
        self::assertTrue($b->log($id, 5, $today, 'Call'));
        self::assertSame($shift('+2 weeks'), $b->person($id)['next_day']);
        // Overdue contact, newest past entry: the interval moves it later.
        self::assertTrue($b->log($this->id, 1, $shift('-3 days'), 'Call'));
        self::assertSame($shift('+11 days'), $b->person($this->id)['next_day']);
    }

    public function testUndoOnlyRightAfterALog(): void
    {
        $b = $this->book;
        $id = $this->id;
        self::assertTrue($b->log($id, 1, '2024-02-29', 'Call'));
        self::assertTrue($b->edit($id, 2, ['weeks'=>'5'] + self::PERSON));
        self::assertFalse($b->undo($id, 2));
        self::assertFalse($b->undo($id, 3));
        self::assertCount(1, $b->history($id));
        self::assertTrue($b->log($id, 3, '2024-03-02', 'Call'));
        $project = $this->container['projectModel']->create(['name'=>'Errands']);
        $this->container['projectUserRoleModel']->addUser($project, $this->owner, Role::PROJECT_MEMBER);
        self::assertGreaterThan(0, $this->container['kinFollowUp']->create($id, 4, $project, 'Follow up'));
        self::assertFalse($b->undo($id, 4));
        self::assertFalse($b->undo($id, 5));
        self::assertCount(2, $b->history($id));
    }

    public function testIntervalChangeKeepsNextDay(): void
    {
        $b = $this->book;
        self::assertTrue($b->edit($this->id, 1, ['weeks'=>'9'] + self::PERSON));
        $person = $b->person($this->id);
        self::assertSame(9, $person['weeks']);
        self::assertSame('2020-01-01', $person['next_day']);
    }

    public function testFutureAnnualDateEntersTheWindowOnItsDay(): void
    {
        $b = $this->book;
        $b->add(['name'=>'Jo', 'birthday'=>'', 'occasion'=>'Wedding', 'special_day'=>'2026-06-11'] + self::PERSON,
            bin2hex(random_bytes(16)));
        $wedding = fn (string $today) => array_values(array_filter($b->dates($b->people(), $today),
            fn ($d) => $d['label'] === 'Wedding'));
        self::assertSame([], $wedding('2026-05-01'));
        self::assertSame('2026-06-11', $wedding('2026-06-01')[0]['day']);
        self::assertSame('2026-06-11', $wedding('2026-06-11')[0]['day']);
        self::assertSame([], $wedding('2026-06-12'));
        self::assertSame('2027-06-11', $wedding('2027-05-20')[0]['day']);
        self::assertTrue($b->edit($this->id, 1, ['special_day'=>'2031-01-10'] + self::PERSON));
        // Before the first occurrence the date never shows, even when its month and day are near.
        self::assertSame([], array_filter($b->dates($b->people(), '2030-01-01'), fn ($d) => $d['label'] === 'First hike'));
        self::assertSame('2031-01-10', array_values(array_filter($b->dates($b->people(), '2031-01-01'),
            fn ($d) => $d['label'] === 'First hike'))[0]['day']);
    }

    public function testNamesSortCaseInsensitivelyAndSurviveEveryEngine(): void
    {
        $b = $this->book;
        $names = ['🙂 Sam', 'Bea', 'zoe'."\u{0308}".' Ng', 'alex', '李雷', 'Alex'];
        $ids = [];
        foreach ($names as $name) {
            $ids[$name] = $b->add(['name'=>$name] + self::PERSON, bin2hex(random_bytes(16)));
            self::assertGreaterThan(0, $ids[$name], $name);
            self::assertSame($name, $b->person($ids[$name])['name']);
        }
        $expected = ['Alex', 'alex', 'Bea', 'Rae', 'zoe'."\u{0308}".' Ng', '李雷', '🙂 Sam'];
        self::assertSame($expected, array_column($b->people(), 'name'));
        self::assertSame($expected, array_column((new Procedure($this->container))->getMyFollowUps(), 'name'));
        self::assertTrue($b->edit($ids['李雷'], 1, ['name'=>str_repeat('雷', 120)] + self::PERSON));
        self::assertFalse($b->edit($ids['李雷'], 2, ['name'=>str_repeat('雷', 121)] + self::PERSON));
    }

    public function testInvalidUtf8IsRejectedBeforeTheDatabase(): void
    {
        $b = $this->book;
        $bad = "Ra\xC3\x28e";
        self::assertSame(0, $b->add(['name'=>$bad] + self::PERSON, bin2hex(random_bytes(16))));
        self::assertSame(['name'], array_keys($b->errors(['name'=>$bad] + self::PERSON)));
        self::assertFalse($b->edit($this->id, 1, ['occasion'=>"\xFF"] + self::PERSON));
        self::assertFalse($b->log($this->id, 1, '2024-01-01', 'Call', "note \xFE"));
        self::assertSame(['note'], array_keys($b->logErrors('2024-01-01', 'Call', "note \xFE", '')));
        $project = $this->container['projectModel']->create(['name'=>'Errands']);
        $this->container['projectUserRoleModel']->addUser($project, $this->owner, Role::PROJECT_MEMBER);
        self::assertSame(0, $this->container['kinFollowUp']->create($this->id, 1, $project, "Call \xC0"));
        self::assertSame(1, $b->person($this->id)['revision']);
        self::assertCount(1, $b->people());
    }

    public function testFieldErrorsNameEachProblem(): void
    {
        $b = $this->book;
        self::assertSame([], $b->errors(self::PERSON));
        self::assertSame(['name', 'email'], array_keys($b->errors(['name'=>'   ', 'email'=>'a@b@c'] + self::PERSON)));
        self::assertSame(['special_day'], array_keys($b->errors(['special_day'=>''] + self::PERSON)));
        self::assertSame(['occasion'], array_keys($b->errors(['occasion'=>''] + self::PERSON)));
        self::assertSame(['weeks', 'next_day'], array_keys($b->errors(['weeks'=>'0', 'next_day'=>'soon'] + self::PERSON)));
        self::assertSame(['birthday'], array_keys($b->errors(['birthday'=>'2999-01-01'] + self::PERSON)));
        self::assertSame(['day', 'kind', 'next_day'], array_keys($b->logErrors('2999-01-01', 'Fax', '', '2000-01-01')));
        self::assertSame(['note'], array_keys($b->logErrors('2024-01-01', 'Call', str_repeat('n', 2001), '')));
        self::assertSame([], $b->logErrors('2024-01-01', 'Call', str_repeat('n', 2000), '2024-01-02'));
    }

    public function testDuplicateSubmitIsRecognised(): void
    {
        $b = $this->book;
        self::assertFalse($b->alreadyLogged($this->id, 1, '2024-01-01', 'Call', 'Hi'));
        self::assertTrue($b->log($this->id, 1, '2024-01-01', 'Call', ' Hi '));
        self::assertTrue($b->alreadyLogged($this->id, 1, '2024-01-01', 'Call', 'Hi '));
        self::assertFalse($b->alreadyLogged($this->id, 1, '2024-01-01', 'Visit', 'Hi'));
        self::assertFalse($b->alreadyLogged($this->id, 1, '2024-01-01', 'Call', 'Other'));
        self::assertTrue($b->edit($this->id, 2, ['weeks'=>'3'] + self::PERSON));
        // A later write means the earlier form is genuinely stale.
        self::assertFalse($b->alreadyLogged($this->id, 1, '2024-01-01', 'Call', 'Hi'));
        self::assertTrue($b->alreadySaved($this->id, 2, ['weeks'=>'3'] + self::PERSON));
        self::assertFalse($b->alreadySaved($this->id, 2, ['weeks'=>'4'] + self::PERSON));
        self::assertFalse($b->alreadySaved($this->id, 1, ['weeks'=>'3'] + self::PERSON));
    }

    public function testOffsetMustBeANonNegativeInteger(): void
    {
        $rpc = new Procedure($this->container);
        self::assertCount(1, $rpc->getMyFollowUps(0));
        foreach ([-1, '1', 1.0, 1.5, null, '0'] as $offset) {
            try {
                $rpc->getMyFollowUps($offset);
                self::fail('Accepted offset '.var_export($offset, true));
            } catch (AccessDeniedException) {
                self::assertTrue(true);
            }
        }
    }

    public function testFollowUpTitleLimits(): void
    {
        $tasks = $this->container['kinFollowUp'];
        $project = $this->container['projectModel']->create(['name'=>'Errands']);
        $this->container['projectUserRoleModel']->addUser($project, $this->owner, Role::PROJECT_MEMBER);
        foreach ([str_repeat('t', 121), "Call\tback", "Call\nback", "Bell \x07", ''] as $title) {
            self::assertSame(0, $tasks->create($this->id, 1, $project, $title), json_encode($title));
            self::assertNotSame('', $tasks->titleError($title));
            self::assertSame(1, $this->book->person($this->id)['revision']);
        }
        self::assertSame('', $tasks->titleError(str_repeat('é', 120)));
        self::assertGreaterThan(0, $tasks->create($this->id, 1, $project, str_repeat('é', 120)));
    }

    public function testDueTodayAndApi(): void
    {
        $b = $this->book;
        $rpc = new Procedure($this->container);
        $today = $b->today();
        $id = $b->add(['name'=>'Alex', 'next_day'=>$today] + self::PERSON, bin2hex(random_bytes(16)));
        self::assertSame([$this->id, $id], array_column($rpc->getMyFollowUps(), 'id'));
        self::assertTrue($b->log($this->id, 1, $today, 'Call', '', '', true));
        self::assertSame([$id, $this->id], array_column($b->people(), 'id'));
        self::assertSame([['id'=>$id, 'name'=>'Alex', 'last_day'=>null, 'next_day'=>$today, 'weeks'=>2]], $rpc->getMyFollowUps());
        self::assertSame([], $rpc->getMyFollowUps(1));
        for ($i=0; $i<50; $i++) {
            $b->add(self::PERSON, bin2hex(random_bytes(16)));
        }
        self::assertCount(50, $rpc->getMyFollowUps());
        self::assertSame([$id], array_column($rpc->getMyFollowUps(50), 'id'));
        $this->container['api']->global = true;
        $this->expectException(AccessDeniedException::class);
        $rpc->getMyFollowUps();
    }

    public function testOtherOwnerEvenAdmin(): void
    {
        $b = $this->book;
        $id = $this->id;
        self::assertTrue($b->log($id, 1, '2020-02-01', 'Call', 'Private'));
        $this->container['userSession']->initialize($this->container['userModel']->getById(1));
        self::assertSame([], (new Procedure($this->container))->getMyFollowUps());
        self::assertSame([], $b->people());
        self::assertSame([], $b->person($id));
        self::assertSame([], $b->history($id));
        self::assertFalse($b->edit($id, 2, self::PERSON));
        self::assertFalse($b->undo($id, 2));
        self::assertFalse($b->log($id, 2, '2020-02-03', 'Call'));
        self::assertFalse($b->delete($id, 2));
        self::assertNotSame($id, $b->add(self::PERSON, self::KEY));
    }

    public function testInactiveAndDeletedOwner(): void
    {
        self::assertTrue($this->book->log($this->id, 1, '2020-02-01', 'Visit'));
        $db = $this->container['db'];
        $db->table('users')->eq('id', $this->owner)->update(['is_active'=>0]);
        self::assertSame([], $this->book->people());
        self::assertFalse($this->book->delete($this->id, 2));
        self::assertTrue($this->container['userModel']->remove($this->owner));
        self::assertSame(0, $db->table('kin_contacts')->count());
        self::assertSame(0, $db->table('kin_interactions')->count());
        $this->expectException(AccessDeniedException::class);
        (new Procedure($this->container))->getMyFollowUps();
    }

    public function testWriteRouteRequiresPostAndCsrf(): void
    {
        $form = ['id'=>(string)$this->id, 'revision'=>'1', 'intent'=>'delete'];
        foreach (['GET', 'POST'] as $method) {
            $data = $form + ['csrf_token'=>$method === 'GET' ? $this->container['token']->getCSRFToken() : ''];
            $request = new Request($this->container, ['REQUEST_METHOD'=>$method], [], $data);
            $this->container['request'] = $request;
            try {
                (new KinController($this->container))->update();
                self::fail('Expected authorization check');
            } catch (AccessForbiddenException) {
                self::assertSame('Rae', $this->book->person($this->id)['name']);
            }
        }
    }

    public function testGroupMembershipAndCustomColumnRules(): void
    {
        $tasks = $this->container['kinFollowUp'];
        $project = $this->container['projectModel']->create(['name'=>'Visitors']);
        $role = $this->container['projectRoleModel']->create($project, 'Coordinator');
        $this->container['projectUserRoleModel']->addUser($project, $this->owner, 'Coordinator');
        $columns = array_keys($this->container['columnModel']->getList($project));
        $this->container['columnRestrictionModel']->create($project, $role, $columns[0],
            ColumnRestrictionModel::RULE_BLOCK_TASK_CREATION);
        $blocked = $this->container['projectModel']->create(['name'=>'Review']);
        $readOnly = $this->container['projectRoleModel']->create($blocked, 'Reviewer');
        $this->container['projectUserRoleModel']->addUser($blocked, $this->owner, 'Reviewer');
        $this->container['projectRoleRestrictionModel']->create($blocked, $readOnly, ProjectRoleRestrictionModel::RULE_TASK_CREATION);
        self::assertSame(0, $tasks->create($this->id, 1, $blocked, 'Send book'));
        $other = $this->container['projectModel']->create(['name'=>'Readers']);
        $group = $this->container['groupModel']->create('Book club');
        $this->container['groupMemberModel']->addUser($group, $this->owner);
        $this->container['projectGroupRoleModel']->addGroup($other, $group, Role::PROJECT_MEMBER);
        self::assertSame([$other=>['name'=>'Readers', 'column'=>'Backlog'], $project=>['name'=>'Visitors', 'column'=>'Ready']],
            $tasks->projects());
        $created = $tasks->create($this->id, 1, $project, 'Send invitation');
        $task = $this->container['taskFinderModel']->getById($created);
        self::assertSame((int)$columns[1], (int)$task['column_id']);
        self::assertSame('Send invitation', $task['title']);
        $this->container['groupMemberModel']->removeUser($group, $this->owner);
        self::assertSame(0, $tasks->create($this->id, 2, $other, 'Send book'));
        $this->container['projectUserRoleModel']->changeUserRole($project, $this->owner, Role::PROJECT_VIEWER);
        self::assertSame(0, $tasks->create($this->id, 2, $project, 'Again'));
    }

    public function testTaskPermissionPreviewAndReplay(): void
    {
        $project = $this->container['projectModel']->create(['name'=>'Shared']);
        $roles = $this->container['projectUserRoleModel'];
        $task = $this->container['kinFollowUp'];
        $id = $this->id;
        $roles->removeUser($project, $this->owner);
        self::assertSame(0, $task->create($id, 1, $project, 'Follow up'));
        $roles->addUser($project, $this->owner, Role::PROJECT_VIEWER);
        self::assertSame([], $task->projects());
        self::assertSame(0, $task->create($id, 1, $project, 'Follow up'));
        $roles->changeUserRole($project, $this->owner, Role::PROJECT_MEMBER);
        self::assertSame([$project=>['name'=>'Shared', 'column'=>'Backlog']], $task->projects());
        self::assertSame(0, $task->create($id, 1, $project, ' '));
        self::assertSame(0, $task->create($id+50, 1, $project, 'Follow up'));
        $created = $task->create($id, 1, $project, 'Follow up');
        self::assertGreaterThan(0, $created);
        self::assertSame(0, $task->create($id, 1, $project, 'Follow up'));
        $row = $this->container['taskFinderModel']->getById($created);
        self::assertSame('Follow up', $row['title']);
        self::assertEmpty($row['description']);
        self::assertEmpty($row['date_due']);
        self::assertSame($this->owner, (int)$row['creator_id']);
        self::assertSame(1, $this->container['db']->table('tasks')->count());
        $this->container['projectModel']->disable($project);
        self::assertSame(0, $task->create($id, 2, $project, 'Again'));
        $this->container['projectModel']->remove($project);
        self::assertSame('Rae', $this->book->person($id)['name']);
        self::assertTrue($this->book->log($id, 2, '2020-02-03', 'Call'));
        self::assertTrue($this->book->delete($id, 3));
        self::assertFalse($this->book->delete($id, 3));
        self::assertSame(0, $this->container['db']->table('kin_interactions')->count());
    }
}

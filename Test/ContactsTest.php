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
        self::assertTrue($b->log($id, 4, '2024-03-01', 'Call'));
        self::assertSame('2024-03-15', $b->person($id)['next_day']);
        self::assertFalse($b->undo($id, 4));
        self::assertTrue($b->undo($id, 5));
        self::assertFalse($b->undo($id, 5));
        self::assertSame('2024-05-01', $b->person($id)['next_day']);
        self::assertCount(3, $b->history($id));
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
        self::assertSame([$other=>'Readers', $project=>'Visitors'], $tasks->projects());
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
        self::assertSame([$project=>'Shared'], $task->projects());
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

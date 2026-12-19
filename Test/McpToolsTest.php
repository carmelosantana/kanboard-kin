<?php
namespace Kanboard\Plugin\Kin\Test;

require_once __DIR__.'/McpTestCase.php';

use DateTimeImmutable;
use DateTimeZone;

final class McpToolsTest extends McpTestCase
{
    private const TABLES = ['kin_contacts', 'kin_interactions'];
    private const RAE = ['name' => 'Rae', 'phone' => '555-0101', 'email' => 'rae@example.test', 'birthday' => '2000-02-29',
        'occasion' => 'First hike', 'special_day' => '2010-03-04', 'weeks' => 2, 'next_day' => '2020-01-01'];
    private int $id;

    protected function setUp(): void
    {
        parent::setUp();
        $this->signIn('owner', 'America/New_York');
        $this->id = $this->call('addContact', self::RAE)['item']['id'];
    }

    private function day(string $change = 'today'): string
    {
        return (new DateTimeImmutable($change, new DateTimeZone('America/New_York')))->format('Y-m-d');
    }

    private function contact(?int $id = null): array
    {
        return $this->call('getContact', ['contact_id' => $id ?? $this->id])['item'];
    }

    /** A write with the revision the contact has now. */
    private function write(string $handler, array $args, ?int $id = null): array
    {
        return $this->call($handler, $args + ['contact_id' => $id ?? $this->id, 'revision' => $this->contact($id)['revision']])['item'];
    }

    /** Catches: form defaults that the tool forgets, and a repeated request_key that adds a second person. */
    public function testAddHasTheFormsDefaultsAndRunsOnce(): void
    {
        self::assertSame(['id' => $this->id] + self::RAE + ['revision' => 1], $this->contact());
        $sam = $this->call('addContact', ['name' => ' Sam ', 'request_key' => 'sam'])['item'];
        self::assertSame(['id' => $sam['id'], 'name' => 'Sam', 'phone' => '', 'email' => '', 'birthday' => '', 'occasion' => '',
            'special_day' => '', 'weeks' => 4, 'next_day' => $this->day(), 'revision' => 1], $sam);
        self::assertSame($sam, $this->call('addContact', ['name' => 'Sam', 'request_key' => 'sam'])['item']);
        $this->call('addContact', ['name' => 'Sam']);
        self::assertSame(3, $this->container['db']->table('kin_contacts')->count());
    }

    /** Catches: private details in the list, and a due or name filter that does not filter. */
    public function testListShowsWhoIsDueAndNoDetails(): void
    {
        $this->call('addContact', ['name' => 'Today']);
        $this->call('addContact', ['name' => 'Later', 'next_day' => $this->day('+1 day')]);
        $this->write('logContact', ['kind' => 'Call', 'day' => '2019-12-01', 'note' => 'secret note']);
        $list = $this->call('listContacts');
        self::assertSame(['owner', $this->day(), null], [$list['account'], $list['today'], $list['next_offset']]);
        self::assertSame(['id' => $this->id, 'name' => 'Rae', 'next_day' => '2020-01-01', 'last_day' => '2019-12-01', 'weeks' => 2, 'due' => true], $list['items'][0]);
        self::assertSame(['Rae' => true, 'Today' => true, 'Later' => false], array_column($list['items'], 'due', 'name'));
        self::assertSame(['Rae', 'Today'], array_column($this->call('listContacts', ['due' => true])['items'], 'name'));
        self::assertSame(['Later', 'Rae'], array_map(fn ($q) => $this->call('listContacts', ['query' => $q])['items'][0]['name'], ['LATE', 'rae']));
        foreach (['555-0101', 'rae@', '2000-02-29', '2010-03-04', 'hike', 'secret'] as $private) {
            self::assertStringNotContainsString($private, json_encode($list));
        }
    }

    /** Catches: the wrong month, or dates of people the caller does not own. */
    public function testDatesInTheNextThirtyDays(): void
    {
        foreach (['Soon' => '+5 days', 'Last' => '+30 days', 'Out' => '+31 days'] as $name => $when) {
            $this->call('addContact', ['name' => $name, 'birthday' => '1992'.substr($this->day($when), 4)]);
        }
        $dates = array_filter($this->call('listDates')['items'], fn ($row) => $row['contact_id'] !== $this->id);
        self::assertSame([['Soon', $this->day('+5 days')], ['Last', $this->day('+30 days')]],
            array_map(fn ($row) => [$row['name'], $row['day']], array_values($dates)));
        self::assertSame(['day', 'contact_id', 'name', 'label'], array_keys(array_values($dates)[0]));
    }

    /** Catches: an update that clears what was left out, or a lost field message. */
    public function testUpdateMergesAndExplains(): void
    {
        self::assertSame(array_replace($this->contact(), ['phone' => '555-0199', 'revision' => 2]), $this->write('updateContact', ['phone' => '555-0199']));
        self::assertSame(['', 12], array_values(array_intersect_key($this->write('updateContact', ['email' => '', 'weeks' => 12]), ['email' => 1, 'weeks' => 1])));

        $before = $this->rows(...self::TABLES);
        foreach (['name' => ' ', 'email' => 'oops', 'birthday' => '2025-02-29', 'weeks' => 53, 'next_day' => '2029-04-31',
            'special_day' => '', 'occasion' => ''] as $field => $bad) {
            self::assertInvalid(fn () => $this->write('updateContact', [$field => $bad]), ': ');
            self::assertInvalid(fn () => $this->call('addContact', [$field => $bad] + self::RAE), ': ');
        }
        self::assertInvalid(fn () => $this->call('addContact', ['name' => 'Sam', 'occasion' => 'Wedding']), 'special_day: ');
        self::assertInvalid(fn () => $this->call('addContact', ['name' => '', 'weeks' => 0]), 'name: Enter a name.; weeks: ');
        self::assertSame($before, $this->rows(...self::TABLES));
    }

    /** Catches: a follow-up day that differs from what the web form sets for the same entry. */
    public function testLogPlansLikeTheWebForm(): void
    {
        $book = $this->container['kinContacts'];
        foreach ([[[], ''], [['next_day' => $this->day('+9 days')], $this->day('+9 days')], [['day' => $this->day('-3 days')], ''],
            [['day' => $this->day('-3 days'), 'next_day' => $this->day('+2 days')], $this->day('+2 days')]] as $i => [$args, $next]) {
            $tool = $this->call('addContact', ['name' => "Tool $i"] + self::RAE)['item']['id'];
            $form = $this->call('addContact', ['name' => "Form $i"] + self::RAE)['item']['id'];
            self::assertTrue($book->log($form, 1, $args['day'] ?? $this->day(), 'Visit', 'Tea', $next));
            $item = $this->write('logContact', $args + ['kind' => 'Visit', 'note' => ' Tea '], $tool);
            self::assertSame([$this->contact($form)['next_day'], 2], [$item['next_day'], $item['revision']], json_encode($args));
            self::assertSame([['day' => $args['day'] ?? $this->day(), 'kind' => 'Visit', 'note' => 'Tea']],
                $this->call('getContact', ['contact_id' => $tool])['items']);
        }
        $before = $this->rows(...self::TABLES);
        foreach (['day' => $this->day('+1 day'), 'kind' => 'Fax', 'note' => str_repeat('x', 2001), 'next_day' => $this->day()] as $field => $bad) {
            self::assertInvalid(fn () => $this->write('logContact', [$field => $bad] + ['kind' => 'Call']), "$field: ");
        }
        self::assertSame($before, $this->rows(...self::TABLES));
    }

    /** Catches: a repeated call that writes twice, and a stale one that writes at all. */
    public function testRepeatsAreSuccessesAndStaleWritesAreRefused(): void
    {
        $log = ['contact_id' => $this->id, 'revision' => 1, 'kind' => 'Call', 'note' => 'Tea'];
        self::assertSame($this->call('logContact', $log), $this->call('logContact', $log));
        $edit = ['contact_id' => $this->id, 'revision' => 2, 'phone' => '1'];
        self::assertSame($this->call('updateContact', $edit), $this->call('updateContact', $edit));
        self::assertSame(3, $this->contact()['revision']);

        $before = $this->rows(...self::TABLES);
        self::assertCount(1, $before[1]);
        foreach ([1, 2, 4] as $revision) {
            self::assertInvalid(fn () => $this->call('logContact', ['revision' => $revision, 'note' => 'New'] + $log), 'changed since');
            self::assertInvalid(fn () => $this->call('updateContact', ['revision' => $revision, 'phone' => '2'] + $edit), 'changed since');
        }
        self::assertSame($before, $this->rows(...self::TABLES));
    }

    /** Catches: a lookup by id alone, or an exception for app admins. An agent account is one more such account. */
    public function testOtherAccountsAreDeniedAndSeeNothing(): void
    {
        $this->write('logContact', ['kind' => 'Call']);
        $before = $this->rows(...self::TABLES);
        foreach (['other', 'admin'] as $name) {
            $this->signIn($name);
            self::assertSame([$name, []], [$this->call('listContacts')['account'], $this->call('listContacts')['items']]);
            self::assertSame([], $this->call('listDates')['items']);
            foreach ([$this->id, 99999] as $id) {
                foreach (['getContact', 'updateContact', 'logContact'] as $handler) {
                    self::assertDenied(fn () => $this->call($handler, ['contact_id' => $id, 'revision' => 2, 'kind' => 'Call'] + self::RAE), $handler);
                }
            }
        }
        self::assertSame($before, $this->rows(...self::TABLES));
    }

    public function testListsArePagedAndWriteNothing(): void
    {
        foreach (range(2, 51) as $n) {
            $this->call('addContact', ['name' => "Person $n", 'birthday' => '1992'.substr($this->day('+3 days'), 4)]);
        }
        foreach (range(1, 51) as $n) {
            $this->write('logContact', ['kind' => 'Call', 'day' => $this->day("-$n days"), 'note' => "Call $n"]);
        }
        $this->write('updateContact', ['birthday' => '1992'.substr($this->day('+3 days'), 4), 'occasion' => '', 'special_day' => '']);
        $before = $this->rows(...self::TABLES);
        self::assertPagesOf51(fn (array $args) => $this->call('listContacts', $args));
        self::assertPagesOf51(fn (array $args) => $this->call('listDates', $args));
        self::assertPagesOf51(fn (array $args) => $this->call('getContact', $args + ['contact_id' => $this->id]));
        self::assertSame($before, $this->rows(...self::TABLES));
    }
}

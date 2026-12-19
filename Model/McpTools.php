<?php
namespace Kanboard\Plugin\Kin\Model;

/** The handlers behind mcp-tools.json. A contact belongs to one account, and nobody else reaches it. */
final class McpTools extends McpBase
{
    private const CONTACT = ['id', 'name', 'phone', 'email', 'birthday', 'occasion', 'special_day', 'weeks', 'next_day', 'revision'];

    public function handlers(): array
    {
        return [
            'listContacts' => $this->listContacts(...),
            'getContact' => $this->getContact(...),
            'listDates' => $this->listDates(...),
            'addContact' => $this->addContact(...),
            'updateContact' => $this->updateContact(...),
            'logContact' => $this->logContact(...),
        ];
    }

    /** Leaves out phone, email, dates and notes, so only a deliberate get sends them. */
    private function listContacts(array $args): array
    {
        $this->caller();
        $today = $this->kinContacts->today();
        $query = trim($args['query'] ?? '');
        $rows = array_filter($this->kinContacts->people(), static fn ($row) =>
            (!($args['due'] ?? false) || $row['next_day'] <= $today)
            && ($query === '' || mb_stripos($row['name'], $query) !== false));
        return $this->reading($today) + $this->page($rows, $args, static fn ($row) => [
            'id' => $row['id'], 'name' => $row['name'], 'next_day' => $row['next_day'], 'last_day' => $row['last_day'],
            'weeks' => $row['weeks'], 'due' => $row['next_day'] <= $today,
        ]);
    }

    private function getContact(array $args): array
    {
        $this->caller();
        $person = $this->person($args['contact_id']);
        return $this->reading($this->kinContacts->today()) + ['item' => $person]
            + $this->page($this->kinContacts->history($person['id']), $args, static fn ($row) => [
                'day' => $row['happened'], 'kind' => $row['kind'], 'note' => $row['note'],
            ]);
    }

    private function listDates(array $args): array
    {
        $this->caller();
        $today = $this->kinContacts->today();
        return $this->reading($today) + $this->page($this->kinContacts->dates($this->kinContacts->people(), $today), $args,
            static fn ($row) => ['day' => $row['day'], 'contact_id' => $row['id'], 'name' => $row['name'], 'label' => $row['label']]);
    }

    private function addContact(array $args): array
    {
        $this->caller();
        // The form's defaults: every four weeks, starting today.
        $data = $this->data($args + ['weeks' => 4, 'next_day' => $this->kinContacts->today()]);
        $id = $this->kinContacts->add($data, $this->requestKey($args));
        return ['item' => $this->person($id ?: $this->refuse('The contact was not added. Try again.'))];
    }

    private function updateContact(array $args): array
    {
        $this->caller();
        $person = $this->person($args['contact_id']);
        $data = $this->data($args + $person);
        if (!$this->kinContacts->edit($person['id'], $args['revision'], $data)
            && !$this->kinContacts->alreadySaved($person['id'], $args['revision'], $data)) {
            $this->changed();
        }
        return ['item' => $this->person($person['id'])];
    }

    private function logContact(array $args): array
    {
        $this->caller();
        $id = $this->person($args['contact_id'])['id'];
        $day = $args['day'] ?? $this->kinContacts->today();
        $entry = [$day, $args['kind'], $args['note'] ?? ''];
        $next = $args['next_day'] ?? '';
        $this->check($this->kinContacts->logErrors(...$entry, next: $next));
        if (!$this->kinContacts->log($id, $args['revision'], ...$entry, next: $next)
            && !$this->kinContacts->alreadyLogged($id, $args['revision'], ...$entry)) {
            $this->changed();
        }
        return ['item' => $this->person($id)];
    }

    /** The form's fields as the strings a form sends, once they are valid. */
    private function data(array $values): array
    {
        $data = [];
        foreach (array_diff(self::CONTACT, ['id', 'revision']) as $field) {
            $data[$field] = (string) ($values[$field] ?? '');
        }
        $this->check($this->kinContacts->errors($data));
        return $data;
    }

    private function reading(string $today): array
    {
        return ['account' => $this->userSession->getUsername(), 'today' => $today];
    }

    private function person(int $id): array
    {
        $row = $this->kinContacts->person($id) ?: $this->deny();
        return array_replace(array_flip(self::CONTACT), array_intersect_key($row, array_flip(self::CONTACT)));
    }

    private function changed(): never
    {
        $this->refuse('The contact has changed since that revision, so nothing was saved. Read it again first.');
    }
}

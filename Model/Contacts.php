<?php
namespace Kanboard\Plugin\Kin\Model;

use DateTimeImmutable;
use DateTimeZone;
use Kanboard\Core\Base;
use PDO;

final class Contacts extends Base
{
    public const KINDS = ['Call', 'Message', 'Visit', 'Email'];

    public function owner(): int
    {
        $id = (int) $this->userSession->getId();
        return $id > 0 && $this->userModel->isActive($id) ? $id : 0;
    }

    public function today(?DateTimeImmutable $now = null): string
    {
        $zone = new DateTimeZone($this->timezoneModel->getCurrentTimezone());
        return ($now ?? new DateTimeImmutable())->setTimezone($zone)->format('Y-m-d');
    }

    private function validDay(string $day): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $day, $parts)
            && checkdate($parts[2], $parts[3], $parts[1]);
    }

    private const LIMITS = ['name'=>120, 'phone'=>60, 'email'=>254, 'birthday'=>10, 'occasion'=>80,
        'special_day'=>10, 'weeks'=>2, 'next_day'=>10];

    /** Field => message for a contact form; empty when it can be saved. */
    public function errors(array $input): array
    {
        return $this->parse($input)[1];
    }

    private function fields(array $input): array
    {
        return $this->parse($input)[0];
    }

    private function text(mixed $value, int $max): bool
    {
        return is_string($value) && mb_check_encoding($value, 'UTF-8') && mb_strlen($value) <= $max;
    }

    private function parse(array $input): array
    {
        $values = $errors = [];
        foreach (self::LIMITS as $field=>$max) {
            $value = $input[$field] ?? null;
            if (!$this->text($value, $max) || preg_match('/[[:cntrl:]]/', $value)) {
                $errors[$field] = t('Shorten this entry or remove unsupported characters.');
                $value = '';
            }
            $values[$field] = trim($value);
        }
        $weeks = filter_var($values['weeks'], FILTER_VALIDATE_INT);
        if ($values['name'] === '') {
            $errors['name'] ??= t('Enter a name.');
        }
        if ($values['email'] !== '' && !filter_var($values['email'], FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = t('Enter a valid email address or leave it blank.');
        }
        if ($weeks === false || $weeks < 1 || $weeks > 52) {
            $errors['weeks'] ??= t('Choose between 1 and 52 weeks.');
        }
        if (!$this->validDay($values['next_day'])) {
            $errors['next_day'] ??= t('Choose a valid date.');
        }
        if ($values['birthday'] !== '' && (!$this->validDay($values['birthday']) || $values['birthday'] > $this->today())) {
            $errors['birthday'] = t('Choose a past date or leave it blank.');
        }
        if ($values['special_day'] !== '' && !$this->validDay($values['special_day'])) {
            $errors['special_day'] = t('Choose a valid date.');
        } elseif ($values['occasion'] !== '' && $values['special_day'] === '') {
            $errors['special_day'] ??= t('Choose the annual date or clear its name.');
        } elseif ($values['occasion'] === '' && $values['special_day'] !== '') {
            $errors['occasion'] ??= t('Name the annual date or clear it.');
        }
        $values['weeks'] = (int) $weeks;
        return [$errors ? [] : $values, $errors];
    }

    public function add(array $input, string $key): int
    {
        $owner = $this->owner();
        $values = $this->fields($input);
        if (!$owner || !$values || !preg_match('/^[a-f0-9]{32}$/D', $key)) {
            return 0;
        }
        $pdo = $this->db->getConnection();
        $sql = 'INSERT INTO kin_contacts (user_id,request_key,name,phone,email,birthday,occasion,special_day,weeks,next_day)
                VALUES (?,?,?,?,?,?,?,?,?,?)';
        $sql .= DB_DRIVER === 'mysql' ? ' ON DUPLICATE KEY UPDATE id=id' : ' ON CONFLICT DO NOTHING';
        $pdo->prepare($sql)->execute([$owner, $key, ...array_values($values)]);
        return (int) $this->db->table('kin_contacts')->eq('user_id', $owner)->eq('request_key', $key)->findOneColumn('id');
    }

    public function person(int $id): array
    {
        $row = $this->db->table('kin_contacts')->eq('user_id', $this->owner())->eq('id', $id)->findOne();
        if (!$row) {
            return [];
        }
        foreach (['id', 'revision', 'weeks'] as $key) {
            $row[$key] = (int) $row[$key];
        }
        return $row;
    }

    // The API shares the list's ordering and latest-day calculation, with a smaller projection.
    public function people(?string $dueBy = null, int $offset = 0): array
    {
        $params = [$this->owner()];
        $sql = 'SELECT c.id, c.name, c.next_day, c.weeks,
                   (SELECT MAX(i.happened) FROM kin_interactions i WHERE i.contact_id=c.id) AS last_day';
        if ($dueBy === null) {
            $sql .= ', c.birthday, c.occasion, c.special_day, c.revision';
        }
        $sql .= ' FROM kin_contacts c WHERE c.user_id=?';
        if ($dueBy !== null) {
            $sql .= ' AND c.next_day<=?';
            $params[] = $dueBy;
        }
        // Byte order on the lowered name, so SQLite, MariaDB and PostgreSQL agree whatever their collation.
        $bytes = match (DB_DRIVER) {
            'mysql' => ' COLLATE utf8mb4_bin',
            'postgres' => ' COLLATE "C"',
            default => '',
        };
        $sql .= ' ORDER BY c.next_day, LOWER(c.name)'.$bytes.', c.name'.$bytes.', c.id';
        if ($dueBy !== null) {
            $sql .= ' LIMIT 50 OFFSET '.max(0, $offset);
        }
        $query = $this->db->getConnection()->prepare($sql);
        $query->execute($params);
        $rows = [];
        while ($r = $query->fetch(PDO::FETCH_ASSOC)) {
            $row = ['id'=>(int)$r['id'], 'name'=>$r['name'], 'last_day'=>$r['last_day'],
                'next_day'=>$r['next_day'], 'weeks'=>(int)$r['weeks']];
            $rows[] = $row + $r;
        }
        return $rows;
    }

    public function dates(array $people, string $today): array
    {
        $end = (new DateTimeImmutable($today))->modify('+30 days')->format('Y-m-d');
        $dates = [];
        foreach ($people as $person) {
            foreach (['birthday'=>t('Birthday'), 'special_day'=>$person['occasion']] as $field=>$label) {
                $day = $person[$field];
                if (!$day) {
                    continue;
                }
                foreach (range((int)substr($today, 0, 4), (int)substr($end, 0, 4)) as $year) {
                    $candidate = $year.substr($day, 4);
                    if (!$this->validDay($candidate)) {
                        $candidate = $year.'-02-28';
                    }
                    if ($candidate >= max($today, $day) && $candidate <= $end) {
                        $dates[] = ['day'=>$candidate, 'name'=>$person['name'], 'id'=>$person['id'], 'label'=>$label];
                    }
                }
            }
        }
        sort($dates);
        return $dates;
    }

    public function history(int $id): array
    {
        $query = $this->db->getConnection()->prepare(
            'SELECT i.* FROM kin_interactions i JOIN kin_contacts c ON c.id=i.contact_id
             WHERE c.id=? AND c.user_id=? ORDER BY i.happened DESC, i.revision DESC'
        );
        $query->execute([$id, $this->owner()]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    public function edit(int $id, int $revision, array $input): bool
    {
        $values = $this->fields($input);
        return $values && $this->change($id, $revision, $values);
    }

    public function claim(int $id, int $revision): bool
    {
        return $this->change($id, $revision, []);
    }

    private function change(int $id, int $revision, array $fields): bool
    {
        $set = ['revision=revision+1'];
        foreach (array_keys($fields) as $key) {
            $set[] = $key.'=?';
        }
        $query = $this->db->getConnection()->prepare('UPDATE kin_contacts SET '.implode(',', $set).
            ' WHERE id=? AND user_id=? AND revision=?');
        $query->execute([...array_values($fields), $id, $this->owner(), $revision]);
        return $query->rowCount() === 1;
    }

    public function delete(int $id, int $revision): bool
    {
        $query = $this->db->getConnection()->prepare('DELETE FROM kin_contacts WHERE id=? AND user_id=? AND revision=?');
        $query->execute([$id, $this->owner(), $revision]);
        return $query->rowCount() === 1;
    }

    /** Field => message for an interaction; empty when it can be logged. */
    public function logErrors(string $day, string $kind, string $note, string $next, bool $quick = false): array
    {
        $errors = [];
        if (!$this->validDay($day) || $day > $this->today()) {
            $errors['day'] = t('Choose today or an earlier date.');
        } elseif ($quick && $day !== $this->today()) {
            $errors['day'] = t('The day has changed. Review the refreshed list.');
        }
        if (!in_array($kind, self::KINDS, true)) {
            $errors['kind'] = t('Choose how you were in touch.');
        }
        if (!$this->text($note, 2000) || str_contains($note, "\0")) {
            $errors['note'] = t('Keep the note to 2000 characters and remove unsupported characters.');
        }
        if ($next !== '' && (!$this->validDay($next) || $next <= $day)) {
            $errors['next_day'] = t('Choose a day after the interaction.');
        }
        return $errors;
    }

    public function log(int $id, int $revision, string $day, string $kind, string $note = '',
                        string $next = '', bool $quick = false): bool
    {
        if ($this->logErrors($day, $kind, $note, $next, $quick)) {
            return false;
        }
        $today = $this->today();
        return $this->record($id, $revision, function ($person) use ($day, $kind, $note, $next, $id, $revision, $today) {
            $latest = (string) $this->db->table('kin_interactions')->eq('contact_id', $id)->desc('happened')->findOneColumn('happened');
            // Today, or newer than every logged day, starts a new interval. A past day never pulls the
            // automatic date earlier; an entry on or before the latest logged day leaves the schedule alone.
            if ($day === $today || $day > $latest) {
                $planned = $next ?: (new DateTimeImmutable($day))->modify('+'.$person['weeks'].' weeks')->format('Y-m-d');
                if ($next === '' && $day < $today) {
                    $planned = max($planned, $person['next_day']);
                }
                if (!$this->db->table('kin_contacts')->eq('id', $id)->update(['next_day'=>$planned])) {
                    return false;
                }
            }
            return $this->db->table('kin_interactions')->insert([
                'contact_id'=>$id, 'revision'=>$revision+1, 'happened'=>$day,
                'kind'=>$kind, 'note'=>trim($note), 'previous_day'=>$person['next_day'],
            ]);
        });
    }

    /** True when the write right after $revision was this very interaction (a repeated submit). */
    public function alreadyLogged(int $id, int $revision, string $day, string $kind, string $note): bool
    {
        $person = $this->person($id);
        if (!$person || $person['revision'] !== $revision + 1 || !$this->text($note, 2000)) {
            return false;
        }
        $event = $this->db->table('kin_interactions')->eq('contact_id', $id)->eq('revision', $revision + 1)->findOne();
        return $event && $event['happened'] === $day && $event['kind'] === $kind && $event['note'] === trim($note);
    }

    /** True when the write right after $revision left the contact exactly as posted. */
    public function alreadySaved(int $id, int $revision, array $input): bool
    {
        $person = $this->person($id);
        $values = $this->fields($input);
        if (!$person || !$values || $person['revision'] !== $revision + 1) {
            return false;
        }
        foreach ($values as $field=>$value) {
            if ((string) $person[$field] !== (string) $value) {
                return false;
            }
        }
        return true;
    }

    /** The latest interaction when it is still the last write, so it can be undone. */
    public function undoable(int $id): array
    {
        $person = $this->person($id);
        if (!$person) {
            return [];
        }
        return $this->db->table('kin_interactions')->eq('contact_id', $id)->eq('revision', $person['revision'])->findOne() ?: [];
    }

    public function undo(int $id, int $revision): bool
    {
        return $this->record($id, $revision, function () use ($id, $revision) {
            $event = $this->db->table('kin_interactions')->eq('contact_id', $id)->eq('revision', $revision);
            $previous = $event->findOneColumn('previous_day');
            return $previous && $this->db->table('kin_contacts')->eq('id', $id)->update(['next_day'=>$previous])
                && $this->db->table('kin_interactions')->eq('contact_id', $id)->eq('revision', $revision)->remove();
        });
    }

    private function record(int $id, int $revision, callable $write): bool
    {
        $pdo = $this->db->getConnection();
        $pdo->beginTransaction();
        try {
            if (!$this->claim($id, $revision) || !$write($this->person($id))) {
                return false;
            }
            return $pdo->commit();
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }
}

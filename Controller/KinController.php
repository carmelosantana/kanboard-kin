<?php
namespace Kanboard\Plugin\Kin\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Controller\PageNotFoundException;

final class KinController extends BaseController
{
    private const CONTACT = ['name', 'phone', 'email', 'birthday', 'occasion', 'special_day', 'weeks', 'next_day'];

    public function index(): void
    {
        if (!$this->kinContacts->owner()) {
            throw new AccessForbiddenException();
        }
        $id = $this->request->getIntegerParam('contact');
        if ($id) {
            $person = $this->kinContacts->person($id);
            if (!$person) {
                throw new PageNotFoundException();
            }
            $this->personPage($person);
            return;
        }
        $this->listPage();
    }

    public function update(): void
    {
        $book = $this->kinContacts;
        if (!$this->request->isPost() || !$book->owner()) {
            throw new AccessForbiddenException();
        }
        $this->checkCSRFForm();
        $data = $this->request->getRawFormValues();
        foreach ($data as $value) {
            if (!is_string($value)) {
                throw new AccessForbiddenException();
            }
        }
        $id = (int) filter_var($data['id'] ?? '', FILTER_VALIDATE_INT);
        $revision = (int) filter_var($data['revision'] ?? '', FILTER_VALIDATE_INT);
        match ($data['intent'] ?? '') {
            'add' => $this->add($data),
            'edit' => $this->edit($id, $revision, $data),
            'quick' => $this->log($id, $revision, $data, true),
            'log' => $this->log($id, $revision, $data, false),
            'undo' => $this->undo($id, $revision, ($data['from'] ?? '') === 'list'),
            'delete' => $this->remove($id, $revision),
            'task' => $this->task($id, $revision, $data),
            default => $this->changed($id),
        };
    }

    private function add(array $data): void
    {
        $key = $data['key'] ?? '';
        if ($this->kinContacts->add($data, $key)) {
            $this->flash->success(t('Contact added.'));
            $this->toList();
            return;
        }
        $draft = $this->draft($data, self::CONTACT);
        if (preg_match('/^[a-f0-9]{32}$/D', $key)) {
            $draft['key'] = $key;
        }
        $this->listPage([
            'contactDraft'=>$draft,
            'contactErrors'=>$this->kinContacts->errors($data) ?: ['form'=>t('The contact could not be added. Try again.')],
        ]);
    }

    private function edit(int $id, int $revision, array $data): void
    {
        $book = $this->kinContacts;
        if ($book->edit($id, $revision, $data)) {
            $this->flash->success(t('Contact saved.'));
            $this->toPerson($id);
            return;
        }
        $person = $book->person($id);
        if (!$person) {
            $this->changed(0);
            return;
        }
        if ($book->alreadySaved($id, $revision, $data)) {
            $this->flash->success(t('Those changes were already saved.'));
            $this->toPerson($id);
            return;
        }
        $this->personPage($person, [
            'contactDraft'=>$this->draft($data, self::CONTACT),
            'contactErrors'=>$book->errors($data) ?: ['form'=>t('This contact changed since the page opened, so nothing was saved. Your changes are still here; save again to keep them.')],
        ]);
    }

    private function log(int $id, int $revision, array $data, bool $quick): void
    {
        $book = $this->kinContacts;
        $day = $data['day'] ?? '';
        [$kind, $note, $next] = $quick ? ['Call', '', ''] : [$data['kind'] ?? '', $data['note'] ?? '', $data['next_day'] ?? ''];
        if ($book->log($id, $revision, $day, $kind, $note, $next, $quick)) {
            if ($quick) {
                $this->toList(['logged'=>$id]);
            } else {
                $this->flash->success(t('Interaction saved.'));
                $this->toPerson($id);
            }
            return;
        }
        $person = $book->person($id);
        if ($person && $book->alreadyLogged($id, $revision, $day, $kind, $note)) {
            $this->flash->success(t('Already saved. Nothing was logged twice.'));
            $quick ? $this->toList(['logged'=>$id]) : $this->toPerson($id);
            return;
        }
        if (!$person || $quick) {
            $this->changed(0);
            return;
        }
        $this->personPage($person, [
            'logDraft'=>$this->draft($data, ['kind', 'day', 'note', 'next_day']),
            'logErrors'=>$book->logErrors($day, $kind, $note, $next) ?: ['form'=>t('This contact changed since the page opened, so nothing was saved. Your entry is still here; save again to log it.')],
        ]);
    }

    private function undo(int $id, int $revision, bool $fromList): void
    {
        if ($this->kinContacts->undo($id, $revision)) {
            $this->flash->success(t('Undone. The previous follow-up day is back.'));
            $fromList ? $this->toList() : $this->toPerson($id);
            return;
        }
        $this->changed($fromList ? 0 : $id);
    }

    private function remove(int $id, int $revision): void
    {
        if ($this->kinContacts->delete($id, $revision)) {
            $this->flash->success(t('Contact deleted.'));
            $this->toList();
            return;
        }
        $this->changed($id);
    }

    private function task(int $id, int $revision, array $data): void
    {
        $project = (int) filter_var($data['project'] ?? '', FILTER_VALIDATE_INT);
        $title = $data['title'] ?? '';
        $error = $this->kinFollowUp->titleError($title);
        $person = $this->kinContacts->person($id);
        if ($error && $person) {
            $this->personPage($person, [
                'taskDraft'=>$this->draft($data, ['title']) + ['project'=>$project],
                'taskErrors'=>['title'=>$error],
            ]);
            return;
        }
        $task = $error ? 0 : $this->kinFollowUp->create($id, $revision, $project, $title);
        if ($task) {
            $this->response->redirect($this->helper->url->to('TaskViewController', 'show', [
                'project_id'=>$project, 'task_id'=>$task,
            ]));
            return;
        }
        $this->flash->failure(t('Could not confirm task creation. Check the project before trying again.'));
        $person ? $this->toPerson($id) : $this->toList();
    }

    /** Nothing typed worth keeping: say so and show the current state. */
    private function changed(int $id): void
    {
        $this->flash->failure(t('The contact or day has changed. Review the refreshed list.'));
        $id && $this->kinContacts->person($id) ? $this->toPerson($id) : $this->toList();
    }

    /** Posted strings for a re-rendered form. They go back into this response only, never a URL or log. */
    private function draft(array $data, array $fields): array
    {
        $draft = [];
        foreach ($fields as $field) {
            $draft[$field] = mb_scrub((string) ($data[$field] ?? ''), 'UTF-8');
        }
        return $draft;
    }

    private function toList(array $query = []): void
    {
        $this->response->redirect($this->helper->url->to('KinController', 'index', ['plugin'=>'Kin'] + $query));
    }

    private function toPerson(int $id): void
    {
        $this->toList(['contact'=>$id]);
    }

    private function page(): array
    {
        return [
            'title'=>t('Kin'), 'today'=>$this->kinContacts->today(), 'zone'=>$this->timezoneModel->getCurrentTimezone(),
            'update'=>$this->helper->url->href('KinController', 'update', ['plugin'=>'Kin']),
            'contactDraft'=>[], 'contactErrors'=>[],
        ];
    }

    private function listPage(array $extra = []): void
    {
        $book = $this->kinContacts;
        $params = $extra + $this->page();
        $today = $params['today'];
        $people = $book->people();
        $undo = [];
        $logged = $this->request->isPost() ? 0 : $this->request->getIntegerParam('logged');
        if ($logged && ($event = $book->undoable($logged))) {
            $undo = ['person'=>$book->person($logged), 'event'=>$event];
        }
        $this->response->html($this->helper->layout->app('Kin:kin/index', $params + [
            'due'=>array_filter($people, fn ($p) => $p['next_day'] <= $today),
            'later'=>array_filter($people, fn ($p) => $p['next_day'] > $today),
            'dates'=>$book->dates($people, $today),
            'undo'=>$undo,
        ]));
    }

    private function personPage(array $person, array $extra = []): void
    {
        $this->response->html($this->helper->layout->app('Kin:kin/person', $extra + $this->page() + [
            'person'=>$person, 'history'=>$this->kinContacts->history($person['id']),
            'projects'=>$this->kinFollowUp->projects(),
            'logDraft'=>[], 'logErrors'=>[], 'taskDraft'=>[], 'taskErrors'=>[],
        ]));
    }
}

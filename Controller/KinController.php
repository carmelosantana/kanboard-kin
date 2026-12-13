<?php
namespace Kanboard\Plugin\Kin\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Controller\PageNotFoundException;

final class KinController extends BaseController
{
    public function index(): void
    {
        $book = $this->kinContacts;
        if (!$book->owner()) {
            throw new AccessForbiddenException();
        }
        $today = $book->today();
        $params = [
            'title'=>t('Kin'), 'today'=>$today, 'zone'=>$this->timezoneModel->getCurrentTimezone(),
            'update'=>$this->helper->url->href('KinController', 'update', ['plugin'=>'Kin']),
        ];
        $id = $this->request->getIntegerParam('contact');
        if ($id) {
            $person = $book->person($id);
            if (!$person) {
                throw new PageNotFoundException();
            }
            $this->response->html($this->helper->layout->app('Kin:kin/person', $params + [
                'person'=>$person, 'history'=>$book->history($id), 'projects'=>$this->kinFollowUp->projects(),
            ]));
            return;
        }
        $people = $book->people();
        $this->response->html($this->helper->layout->app('Kin:kin/index', $params + [
            'due'=>array_filter($people, fn ($p) => $p['next_day'] <= $today),
            'later'=>array_filter($people, fn ($p) => $p['next_day'] > $today),
            'dates'=>$book->dates($people, $today),
        ]));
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
        $intent = $data['intent'] ?? '';
        $target = ['plugin'=>'Kin'];
        if ($intent === 'task') {
            $project = (int) filter_var($data['project'] ?? '', FILTER_VALIDATE_INT);
            $task = $this->kinFollowUp->create($id, $revision, $project, $data['title'] ?? '');
            if ($task) {
                $this->response->redirect($this->helper->url->to('TaskViewController', 'show', [
                    'project_id'=>$project, 'task_id'=>$task,
                ]));
                return;
            }
            $this->flash->failure(t('Could not confirm task creation. Check the project before trying again.'));
        } else {
            $ok = match ($intent) {
                'add' => $book->add($data, $data['key'] ?? ''),
                'edit' => $book->edit($id, $revision, $data),
                'delete' => $book->delete($id, $revision),
                'quick' => $book->log($id, $revision, $data['day'] ?? '', 'Call', '', '', true),
                'log' => $book->log($id, $revision, $data['day'] ?? '', $data['kind'] ?? '',
                    $data['note'] ?? '', $data['next_day'] ?? ''),
                'undo' => $book->undo($id, $revision),
                default => false,
            };
            if (!$ok) {
                $this->flash->failure(match ($intent) {
                    'add','edit' => t('Check the name, email, dates and interval. An annual date needs both a label and a date.'),
                    'log' => t('Check the interaction date and choose a later follow-up day. Refresh if the contact changed.'),
                    default => t('The contact or day has changed. Review the refreshed list.'),
                });
            } elseif ($intent === 'quick') {
                $this->flash->success(t('Call logged. Open the contact to undo.'));
            }
        }
        if (in_array($intent, ['edit','log','undo','task'], true) && $book->person($id)) {
            $target['contact'] = $id;
        }
        $this->response->redirect($this->helper->url->to('KinController', 'index', $target));
    }
}

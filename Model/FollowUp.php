<?php
namespace Kanboard\Plugin\Kin\Model;

use Kanboard\Core\Base;
use Kanboard\Core\Security\Role;

final class FollowUp extends Base
{
    /** [column id, column title] of the first column where the owner may create, or []. */
    private function destination(int $project): array
    {
        $owner = $this->kinContacts->owner();
        if (!$owner || $project < 1 || empty($this->projectModel->getById($project)['is_active'])) {
            return [];
        }
        $role = $this->projectUserRoleModel->getUserRole($project, $owner);
        if (!$role || $role === Role::PROJECT_VIEWER
            || !$this->helper->user->hasProjectAccess('TaskCreationController', 'save', $project)) {
            return [];
        }
        foreach ($this->columnModel->getList($project) as $column => $title) {
            if ($this->helper->projectRole->canCreateTaskInColumn($project, $column)) {
                return [(int) $column, (string) $title];
            }
        }
        return [];
    }

    /** Project id => ['name', 'column'] for every project that can receive a follow-up task. */
    public function projects(): array
    {
        $owner = $this->kinContacts->owner();
        $list = [];
        foreach ($owner ? $this->projectUserRoleModel->getActiveProjectsByUser($owner) : [] as $id => $name) {
            if ($column = $this->destination((int) $id)) {
                $list[$id] = ['name'=>$name, 'column'=>$column[1]];
            }
        }
        return $list;
    }

    /** Why a title cannot be sent to a project, or '' when it can. */
    public function titleError(string $title): string
    {
        if (!mb_check_encoding($title, 'UTF-8') || preg_match('/[[:cntrl:]]/', $title)) {
            return t('Use one line without unsupported characters.');
        }
        $title = trim($title);
        if ($title === '') {
            return t('Enter a title.');
        }
        return mb_strlen($title) > 120 ? t('Keep the title to 120 characters.') : '';
    }

    public function create(int $id, int $revision, int $project, string $title): int
    {
        if ($this->titleError($title)) {
            return 0;
        }
        $title = trim($title);
        [$column] = $this->destination($project) ?: [0];
        // Reserve outside the native write. Synchronous listeners can commit or throw after creation.
        if (!$column || !$this->kinContacts->claim($id, $revision)) {
            return 0;
        }
        try {
            return $this->taskCreationModel->create([
                'title'=>$title, 'project_id'=>$project, 'column_id'=>$column,
            ]);
        } catch (\Throwable $error) {
            $this->logger->warning('Kin task creation interrupted ('.$error::class.')');
            return 0;
        }
    }
}

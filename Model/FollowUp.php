<?php
namespace Kanboard\Plugin\Kin\Model;

use Kanboard\Core\Base;
use Kanboard\Core\Security\Role;

final class FollowUp extends Base
{
    private function destination(int $project): int
    {
        $owner = $this->kinContacts->owner();
        if (!$owner || $project < 1 || empty($this->projectModel->getById($project)['is_active'])) {
            return 0;
        }
        $role = $this->projectUserRoleModel->getUserRole($project, $owner);
        if (!$role || $role === Role::PROJECT_VIEWER
            || !$this->helper->user->hasProjectAccess('TaskCreationController', 'save', $project)) {
            return 0;
        }
        foreach ($this->columnModel->getList($project) as $column => $title) {
            if ($this->helper->projectRole->canCreateTaskInColumn($project, $column)) {
                return (int) $column;
            }
        }
        return 0;
    }

    public function projects(): array
    {
        $owner = $this->kinContacts->owner();
        if (!$owner) {
            return [];
        }
        return array_filter($this->projectUserRoleModel->getActiveProjectsByUser($owner),
            fn ($id) => $this->destination($id), ARRAY_FILTER_USE_KEY);
    }

    public function create(int $id, int $revision, int $project, string $title): int
    {
        $title = trim($title);
        if (empty($title) || mb_strlen($title) > 120 || preg_match('/[[:cntrl:]]/', $title)) {
            return 0;
        }
        $column = $this->destination($project);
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

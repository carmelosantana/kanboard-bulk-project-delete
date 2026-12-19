<?php

namespace Kanboard\Plugin\BulkProjectDelete\Model;

use Kanboard\Core\Base;

/** Counts what deleting projects would destroy. Reads only. */
class ProjectImpactModel extends Base
{
    /** Ids per query, well under every database's parameter limit. */
    private const CHUNK = 500;

    /**
     * @param list<int> $projectIds
     * @return array{rows: list<array{id: int, name: string, tasks: int, subtasks: int, comments: int, files: int, bytes: int}>, totals: array<string, int>, not_found: list<int>}
     */
    public function forProjects(array $projectIds): array
    {
        $totals = ['tasks' => 0, 'subtasks' => 0, 'comments' => 0, 'files' => 0, 'bytes' => 0];
        $found = [];
        foreach (array_chunk($projectIds, self::CHUNK) as $ids) {
            foreach ($this->db->table('projects')->columns('id', 'name')->in('id', $ids)->findAll() as $project) {
                $found[(int) $project['id']] = ['id' => (int) $project['id'], 'name' => $project['name']] + $totals;
            }
            $this->add($found, 'tasks', $ids);
            $this->add($found, 'subtasks', $ids, true);
            $this->add($found, 'comments', $ids, true);
            $this->add($found, 'task_has_files', $ids, true);
            $this->add($found, 'project_has_files', $ids);
        }

        $rows = [];
        $notFound = [];
        foreach ($projectIds as $id) {
            if (! isset($found[$id])) {
                $notFound[] = $id;
                continue;
            }
            $rows[] = $found[$id];
            foreach ($totals as $key => $total) {
                $totals[$key] = $total + $found[$id][$key];
            }
        }

        return ['rows' => $rows, 'totals' => $totals, 'not_found' => $notFound];
    }

    /** Add one table's counts per project. A table without a project_id is joined to its tasks. */
    private function add(array &$found, string $table, array $ids, bool $throughTasks = false): void
    {
        $isFiles = str_ends_with($table, '_has_files');
        $project = ($throughTasks ? 'tasks' : $table).'.project_id';
        $columns = [$project, 'COUNT(*) AS total'];
        if ($isFiles) {
            $columns[] = "SUM($table.size) AS bytes";
        }

        $query = $this->db->table($table)->columns(...$columns)->in($project, $ids)->groupBy($project);
        if ($throughTasks) {
            $query->join('tasks', 'id', 'task_id');
        }
        foreach ($query->findAll() as $row) {
            $id = (int) $row['project_id'];
            $found[$id][$isFiles ? 'files' : $table] += (int) $row['total'];
            $found[$id]['bytes'] += (int) ($row['bytes'] ?? 0);
        }
    }
}

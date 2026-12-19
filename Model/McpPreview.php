<?php

declare(strict_types=1);

namespace Kanboard\Plugin\BulkProjectDelete\Model;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;

/** McpServer has already authenticated a named token. This callback is not a JSON-RPC method. */
final class McpPreview extends Base
{
    private const MAX_PROJECTS = 50;
    private const MAX_NAME_LENGTH = 200;

    /** Counts only. A person deletes: the link opens the page with the typed confirmation. */
    public function previewImpact(array $args): array
    {
        if (! $this->userSession->isAdmin()) {
            throw new AccessDeniedException();
        }
        $ids = $args['project_ids'];
        if ($ids === [] || count($ids) > self::MAX_PROJECTS || min($ids) < 1) {
            throw new InvalidArgumentException('Pass 1 to '.self::MAX_PROJECTS.' project IDs, each 1 or higher.');
        }

        $impact = (new ProjectImpactModel($this->container))->forProjects(array_values(array_unique($ids)));
        $result = [
            'projects' => array_map(
                static fn (array $row): array => ['name' => mb_substr($row['name'], 0, self::MAX_NAME_LENGTH)] + $row,
                $impact['rows']
            ),
            'totals' => $impact['totals'],
            'not_found' => $impact['not_found'],
        ];
        if ($impact['rows'] !== []) {
            $result['confirm_url'] = $this->helper->url->to(
                'BulkDeleteController',
                'confirm',
                ['plugin' => 'BulkProjectDelete', 'project_ids' => array_column($impact['rows'], 'id')],
                '',
                // Core's absolute links fall back to http://localhost/ when no application URL is set.
                (string) $this->configModel->get('application_url') !== ''
            );
        }

        return $result;
    }
}

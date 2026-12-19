<?php

namespace Kanboard\Plugin\BulkProjectDelete\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\BulkProjectDelete\Model\ProjectImpactModel;

class BulkDeleteController extends BaseController
{
    /**
     * GET/POST — show a confirmation page listing the selected projects and their impact.
     *
     * Read-only. Deletion happens in remove(), which checks CSRF and the typed word again.
     */
    public function confirm()
    {
        if (! $this->userSession->isAdmin()) {
            throw new AccessForbiddenException();
        }

        // Accept project_ids from POST body or GET query string.
        //
        // confirm() is read-only — no mutation. The initial POST from the JS selection
        // form (task-03) does NOT carry a CSRF token (that token lives in the confirm
        // template for task-05's destructive action). We therefore read the raw POST
        // values here rather than getValues(), which requires a valid CSRF token.
        $post   = $this->request->getRawFormValues();
        $get    = isset($_GET['project_ids']) ? (array) $_GET['project_ids'] : [];
        $rawIds = isset($post['project_ids']) ? (array) $post['project_ids'] : $get;

        // Cast to int, drop zeros/dupes.
        $projectIds = array_values(array_unique(array_filter(array_map('intval', $rawIds))));

        $impact = (new ProjectImpactModel($this->container))->forProjects($projectIds);
        $params = ['rows' => $impact['rows'], 'totals' => $impact['totals']];

        // The project list posts the selection and puts the fragment in its modal.
        // A link (GET) opens the same content as a page of its own.
        $this->response->html($this->request->isPost()
            ? $this->template->render('BulkProjectDelete:remove/confirm', $params)
            : $this->helper->layout->app('BulkProjectDelete:remove/confirm', $params + [
                'title'     => t('Confirm project deletion'),
                'full_page' => true,
            ])
        );
    }

    /**
     * POST — perform the bulk delete.
     *
     * Loops over each submitted project id; for each, opens a PER-PROJECT transaction,
     * deletes the two orphan-gap tables (custom_filters, invites) that core's cascade
     * misses, then calls core's file-aware projectModel->remove().  One failure never
     * aborts the rest.
     *
     * CSRF: the confirm template uses <?= $this->form->csrf() ?> (form-body token),
     * so we verify with checkCSRFForm() — NOT checkCSRFParam().
     *
     * PicoDb tx API verified against libs/picodb/lib/PicoDb/Database.php:
     *   startTransaction() / closeTransaction() / cancelTransaction()
     */
    public function remove()
    {
        if (! $this->userSession->isAdmin()) {
            throw new AccessForbiddenException();
        }

        $this->checkCSRFForm();

        $values = $this->request->getValues();
        $rawIds = $values['project_ids'] ?? [];
        // Cast to int, drop zeros (blank/whitespace entries cast to 0).
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) $rawIds))));

        // The typed DELETE gate is enforced here, not only in the browser JS.
        // The posted project_count is required and must match the ids received.
        $confirmed = ($values['confirm_word'] ?? null) === 'DELETE';
        $count     = $values['project_count'] ?? null;
        $countOk   = is_string($count) && ctype_digit($count) && (int) $count === count($ids);

        if (! $confirmed || ! $countOk) {
            $this->flash->failure(t('Deletion not confirmed. Type DELETE to confirm; no projects were deleted.'));
            $this->response->redirect($this->helper->url->to('ProjectListController', 'show'));
            return;
        }

        $report = ['deleted' => [], 'failed' => []];

        foreach ($ids as $projectId) {
            $project = $this->projectModel->getById($projectId);
            if (empty($project)) {
                $report['failed'][$projectId] = 'not found';
                continue;
            }

            $this->db->startTransaction();
            try {
                // Audit-first: the line is written BEFORE any destructive work.
                // projectModel->remove() deletes attachment files from disk, which a
                // rollback cannot restore, so nothing fallible may run after it
                // except the commit. If this write throws, nothing is deleted.
                // The username and name are JSON-encoded so a crafted value cannot forge
                // extra fields or log lines.
                $this->logger->info(sprintf(
                    'BulkProjectDelete: user_id=%d username=%s deleting project_id=%d name=%s',
                    $this->userSession->getId(),
                    json_encode((string) $this->userSession->getUsername(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
                    $projectId,
                    json_encode((string) $project['name'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
                ));

                // Close orphan gaps that core's FK cascade does not cover.
                // These must run BEFORE projectModel->remove() deletes the projects row.
                $this->db->table('custom_filters')->eq('project_id', $projectId)->remove();
                $this->db->table('invites')->eq('project_id', $projectId)->remove();

                // Core file-aware cascade: removes disk files, task_has_files,
                // project_has_files, tags, then the projects row itself.
                if (! $this->projectModel->remove($projectId)) {
                    throw new \RuntimeException('projectModel::remove returned false');
                }

                $this->db->closeTransaction();
                $report['deleted'][$projectId] = $project['name'];
            } catch (\Throwable $e) {
                $this->db->cancelTransaction();
                $report['failed'][$projectId] = $e->getMessage();
            }
        }

        $this->flash->success(t('%d project(s) deleted.', count($report['deleted'])));
        if (! empty($report['failed'])) {
            $this->flash->failure(t('%d project(s) could not be deleted.', count($report['failed'])));
        }
        $this->response->redirect($this->helper->url->to('ProjectListController', 'show'));
    }
}

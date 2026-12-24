<?php

declare(strict_types=1);

namespace kintai\UI\Controller\Web\Staff;

use kintai\Core\Repositories\ShiftTypeRepositoryInterface;
use kintai\Core\Repositories\StoreRepositoryInterface;
use kintai\Core\Repositories\UserShiftTypeRateRepositoryInterface;
use kintai\Core\Request;
use kintai\Core\Response;
use kintai\Core\Services\AuditLogger;
use kintai\Core\Services\EmployeeDirectory;
use kintai\Core\Services\PdfCjkFontResolver;
use kintai\UI\Controller\Web\HasAdminAccess;
use kintai\UI\ViewRenderer;

/** Exports de la liste du personnel : JSON, aperçu et fichier PDF. */
final class AdminUserExportController
{
    use HasAdminAccess;

    public function __construct(
        private readonly ViewRenderer $view,
        private readonly StoreRepositoryInterface $stores,
        private readonly ShiftTypeRepositoryInterface $shiftTypes,
        private readonly UserShiftTypeRateRepositoryInterface $userRates,
        private readonly AuditLogger $auditLogger,
        private readonly EmployeeDirectory $directory,
    ) {}

    public function exportUsersJson(Request $request): Response
    {
        $rows = $this->usersForExport($request);

        $this->auditLogger->log($request, 'export.employees_json', 'user', 0, ['count' => count($rows)]);

        return Response::jsonDownload(['data' => $rows], 'employees_' . date('Ymd') . '.json');
    }

    /**
     * Aperçu HTML du PDF (route .../export/pdf) : pas de téléchargement
     * automatique, la même vue users-export-pdf.php est rendue directement
     * dans le navigateur avec une barre d'outils (impression / téléchargement
     * réel / fermer), comme les rapports RH. Le fichier PDF n'est généré
     * (via mPDF) que si l'utilisateur clique "Télécharger" (exportUsersPdfDownload()).
     */
    public function exportUsersPdf(Request $request): Response
    {
        $rows = $this->usersForExport($request);

        $storeId = (int) ($request->query('store_id') ?? 0);
        $downloadUrl = $this->base() . '/admin/users/export/pdf/download' . ($storeId !== 0 ? '?store_id=' . $storeId : '');

        $html = $this->view->render('staff.users-export-pdf', [
            'rows'         => $rows,
            'generated_at' => date('Y-m-d H:i'),
            'downloadUrl'  => $downloadUrl,
        ]);

        return Response::html($html);
    }

    public function exportUsersPdfDownload(Request $request): Response
    {
        $rows = $this->usersForExport($request);

        $html = $this->view->render('staff.users-export-pdf', [
            'rows'         => $rows,
            'generated_at' => date('Y-m-d H:i'),
        ]);

        $tmpDir = storage_path('app/mpdf');
        if (!is_dir($tmpDir)) {
            mkdir($tmpDir, 0755, true);
        }

        $mpdf = new \Mpdf\Mpdf(PdfCjkFontResolver::applyTo([
            'mode'          => 'utf-8',
            'format'        => 'A4-L',
            'margin_left'   => 10,
            'margin_right'  => 10,
            'margin_top'    => 12,
            'margin_bottom' => 12,
            'tempDir'       => $tmpDir,
        ]));
        $mpdf->SetTitle('Employés');
        $mpdf->WriteHTML($html);

        $this->auditLogger->log($request, 'export.employees_pdf', 'user', 0, ['count' => count($rows)]);

        return Response::pdf(
            $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN),
            'employees_' . date('Ymd') . '.pdf',
        );
    }

    /**
     * Liste des employés visibles (mêmes filtres store_id que la page), avec
     * coordonnées et taux horaires — pour les exports PDF/JSON.
     */
    private function usersForExport(Request $request): array
    {
        $managedIds = $this->managedIds($request);

        $users = $this->directory->visible($managedIds);

        $availableStores = $this->availableStores($managedIds);
        $availableStoreIds = array_map(fn($s) => (int) $s['id'], $availableStores);
        $storeNames = [];
        foreach ($availableStores as $s) {
            $storeNames[(int) $s['id']] = $s['name'] ?? '';
        }

        $userStoreIds = $this->directory->storeIdsByUser($users, $availableStoreIds);
        $users        = EmployeeDirectory::filterByStore($users, $userStoreIds, (int) ($request->query('store_id') ?? 0));

        usort($users, fn($a, $b) => strcmp(
            strtolower($a['display_name'] ?? $a['email'] ?? ''),
            strtolower($b['display_name'] ?? $b['email'] ?? ''),
        ));

        $shiftTypeNames = [];
        foreach ($this->shiftTypes->findAll() as $t) {
            $shiftTypeNames[(int) $t['id']] = $t['name'] ?? ('#' . $t['id']);
        }

        $rows = [];
        foreach ($users as $u) {
            $uid = (int) $u['id'];

            $rates = [];
            foreach ($this->userRates->findByUser($uid) as $r) {
                $tid = (int) $r['shift_type_id'];
                $rates[] = [
                    'shift_type'  => $shiftTypeNames[$tid] ?? ('#' . $tid),
                    'hourly_rate' => (float) $r['hourly_rate'],
                ];
            }

            $storeLabels = array_values(array_filter(array_map(
                fn($sid) => $storeNames[$sid] ?? null,
                $userStoreIds[$uid] ?? [],
            )));

            $rows[] = [
                'id'            => $uid,
                'employee_code' => $u['employee_code'] ?? null,
                'last_name'     => $u['last_name'] ?? '',
                'first_name'    => $u['first_name'] ?? '',
                'display_name'  => $u['display_name'] ?? '',
                'email'         => $u['email'] ?? '',
                'phone'         => $u['phone'] ?? null,
                'mobile_phone'  => $u['mobile_phone'] ?? null,
                'postal_code'   => $u['postal_code'] ?? null,
                'address'       => $u['address'] ?? null,
                'stores'        => $storeLabels,
                'is_admin'      => !empty($u['is_admin']),
                'is_active'     => !empty($u['is_active']) && empty($u['deleted_at']),
                'hourly_rates'  => $rates,
            ];
        }

        return $rows;
    }
}

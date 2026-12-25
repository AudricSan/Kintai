<?php

declare(strict_types=1);

namespace kintai\UI\Controller\Web\Scheduling;

use kintai\UI\Controller\Web\HasAdminAccess;
use kintai\Core\Repositories\ImportAliasRepositoryInterface;
use kintai\Core\Repositories\ShiftRepositoryInterface;
use kintai\Core\Repositories\ShiftTypeRepositoryInterface;
use kintai\Core\Repositories\StoreRepositoryInterface;
use kintai\Core\Repositories\StoreUserRepositoryInterface;
use kintai\Core\Repositories\UserRepositoryInterface;
use kintai\Core\Request;
use kintai\Core\Response;
use kintai\Core\Services\AuditLogger;
use kintai\Core\Services\RoleAssignmentSyncService;
use kintai\UI\ViewRenderer;
use kintai\Core\Services\ExcelShiftImport\ExcelShiftImportService;
use kintai\Core\Services\ShiftWageCalculator;
use kintai\Core\Services\ShiftWriter;
use kintai\Core\Exceptions\ValidationException;
use kintai\Core\Validation\ApiPayloadRules;

final class AdminShiftImportController
{
    use HasAdminAccess;

    public function __construct(
        private readonly ViewRenderer $view,
        private readonly UserRepositoryInterface $users,
        private readonly StoreRepositoryInterface $stores,
        private readonly ShiftRepositoryInterface $shifts,
        private readonly ShiftTypeRepositoryInterface $shiftTypes,
        private readonly StoreUserRepositoryInterface $storeUsers,
        private readonly AuditLogger $auditLogger,
        private readonly ImportAliasRepositoryInterface $importAliases,
        private readonly RoleAssignmentSyncService $roleSync,
        private readonly ShiftWriter $writer,
    ) {}

    public function importShifts(Request $request): Response
    {
        $managedIds = $this->managedIds($request);
        return Response::html($this->view->render('scheduling.shifts-import', [
            'title'      => 'Importer des shifts Excel',
            'all_stores' => $this->availableStores($managedIds),
            'error'      => $request->query('error'),
        ], 'layout.app'));
    }

    public function processImport(Request $request): Response
    {
        $storeId = (int) $request->post('store_id', 0);
        $this->assertStoreAccess($request, $storeId);

        $file = $_FILES['excel_file'] ?? null;
        if (!$file || $file['error'] !== UPLOAD_ERR_OK || empty($file['tmp_name'])) {
            return Response::redirect($this->base() . '/admin/shifts/import?error=upload');
        }

        if ($file['size'] > 20 * 1024 * 1024) {
            return Response::redirect($this->base() . '/admin/shifts/import?error=upload');
        }

        $allowedExtensions = ['xlsx', 'xls', 'xlsm', 'csv', 'ods'];
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, $allowedExtensions, true)) {
            return Response::redirect($this->base() . '/admin/shifts/import?error=upload');
        }

        $allowedMimes = [
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/vnd.ms-excel',
            'application/vnd.ms-excel.sheet.macroEnabled.12',
            'text/csv',
            'application/vnd.oasis.opendocument.spreadsheet',
        ];
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);
        if ($mime !== false && !in_array($mime, $allowedMimes, true)) {
            return Response::redirect($this->base() . '/admin/shifts/import?error=upload');
        }

        $uploadDir = BASE_PATH . '/storage/uploads/' . $storeId . '/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }

        $originalName = basename($file['name']);
        $safeName     = preg_replace('/[\p{C}]/u', '', $originalName);
        $ext          = pathinfo($safeName, PATHINFO_EXTENSION);
        $baseName     = $ext !== '' ? substr($safeName, 0, -(strlen($ext) + 1)) : $safeName;

        // Heure comprise dans le nom : deux imports du même fichier le même jour s'écrasaient (audit n°8). Suffixe
        // numéroté si deux envois tombent dans la même seconde.
        $suffix     = $ext !== '' ? '.' . $ext : '';
        $backupName = sprintf('Upload_%s-File(%s)%s', date('Y_m_d_His'), $baseName, $suffix);
        for ($n = 2; file_exists($uploadDir . $backupName); $n++) {
            $backupName = sprintf('Upload_%s-File(%s)-%d%s', date('Y_m_d_His'), $baseName, $n, $suffix);
        }
        $backupPath = $uploadDir . $backupName;

        $filePath = move_uploaded_file($file['tmp_name'], $backupPath) ? $backupPath : $file['tmp_name'];
        $this->pruneStoreUploads($uploadDir, 5);

        try {
            $settings = $this->stores->getImportSettings($storeId);
            $service  = new ExcelShiftImportService($settings);
            $entries  = $service->parse($filePath, $file['name']);
        } catch (\Throwable) {
            return Response::redirect($this->base() . '/admin/shifts/import?error=parse');
        }

        if (empty($entries)) {
            return Response::redirect($this->base() . '/admin/shifts/import?error=empty');
        }

        $entries  = $this->mergeAdjacentEntries($entries);
        $storeMembers = $this->activeStoreMembers($storeId);

        $aliases = $this->importAliases->findByStore($storeId);
        $aliases = $this->filterImportAliases($storeId, $aliases, $storeMembers);
        $entries = $this->resolveEntryUserIds($entries, $storeMembers, $aliases);

        foreach ($entries as &$e) {
            $e['db_exact_match']    = false;
            $e['db_overlap']        = false;
            $e['db_overlap_shifts'] = [];
            $e['db_duplicate']      = false;
            $e['db_tombstone_match'] = false;
            $e['db_other_employee_conflict'] = false;

            $uid   = (int) ($e['user_id'] ?? 0);
            $date  = $e['date'] ?? '';
            $start = $e['start_time'] ?? '00:00';
            $end   = $e['end_time']   ?? '00:00';
            $cross = ($start !== $end && strtotime($end) !== false && strtotime($start) !== false && strtotime($end) <= strtotime($start)) ? 1 : 0;

            if ($uid <= 0 || $date === '') { continue; }

            foreach ($this->shifts->findByUserAndDate($uid, $storeId, $date) as $ex) {
                if (!empty($ex['deleted_at'])) { continue; }
                $exCross = (int) ($ex['cross_midnight'] ?? 0);
                if (($ex['start_time'] ?? '') === $start && ($ex['end_time'] ?? '') === $end) {
                    $e['db_exact_match'] = true;
                } elseif ($this->timeSlotsOverlap($date, $start, $end, $cross, $ex['shift_date'], $ex['start_time'] ?? '', $ex['end_time'] ?? '', $exCross)) {
                    $e['db_overlap'] = true;
                    $e['db_overlap_shifts'][] = [
                        'start_time' => $ex['start_time'] ?? '',
                        'end_time'   => $ex['end_time']   ?? '',
                    ];
                }
            }
            foreach ($this->shifts->findByDate($storeId, $date) as $ex) {
                if (!empty($ex['deleted_at'])
                    || (int) ($ex['user_id'] ?? 0) === $uid
                    || ($ex['start_time'] ?? '') !== $start
                    || ($ex['end_time'] ?? '') !== $end
                ) {
                    continue;
                }
                $existingUser = $this->users->findById((int) ($ex['user_id'] ?? 0));
                if ($existingUser !== null && !empty($existingUser['deleted_at'])) {
                    $e['db_tombstone_match'] = true;
                } else {
                    $e['db_other_employee_conflict'] = true;
                }
            }
            $e['db_duplicate'] = $e['db_exact_match'] || $e['db_overlap'];
        }
        unset($e);

        $importMonths = array_unique(array_filter(array_map(fn($e) => substr($e['date'] ?? '', 0, 7), $entries)));
        $importMonth = count($importMonths) === 1 ? reset($importMonths) : '';

        return Response::html($this->view->render('scheduling.shifts-import-preview', [
            'title'        => 'Prévisualisation — Import shifts',
            'entries'      => $entries,
            'store_id'     => $storeId,
            'all_users'    => $storeMembers,
            'import_month' => $importMonth,
            // Modale de création rapide : sélecteur de rôle dynamique (table roles)
            'assignable_roles'      => $this->roleSync->assignableStoreRoles(),
            'default_store_role_id' => (int) ($this->roleSync->defaultStoreRole()['id'] ?? 0),
        ], 'layout.app'));
    }

    public function confirmImport(Request $request): Response
    {
        $storeId = (int) $request->post('store_id', 0);
        $this->assertStoreAccess($request, $storeId);

        $shiftsJson = $request->post('shifts_json', '');
        $shifts     = is_string($shiftsJson) ? (json_decode($shiftsJson, true) ?: []) : [];
        if (empty($shifts)) {
            return Response::redirect($this->base() . '/admin/shifts?success=imported&count=0');
        }

        return $this->importAliases->transaction(
            fn(): Response => $this->applyImport($request, $storeId, $shifts)
        );
    }

    private function applyImport(Request $request, int $storeId, array $shifts): Response
    {
        $cfg         = $this->stores->getImportSettings($storeId);
        $pauseAfter  = (int) ($cfg['auto_pause_after_minutes'] ?? 0);
        $pauseDur    = (int) ($cfg['auto_pause_minutes']       ?? 30);
        $shiftTypes  = $this->shiftTypes->findActive($storeId);
        $wageCalc    = new ShiftWageCalculator();
        $assignableIds = array_fill_keys(
            array_map(static fn(array $user): int => (int) $user['id'], $this->activeStoreMembers($storeId)),
            true
        );

        $coveredDates = [];
        $validShifts = [];
        $skipped = 0;
        foreach ($shifts as $s) {
            $uid  = (int) ($s['user_id'] ?? 0);
            $date = trim($s['date'] ?? '');
            if ($uid <= 0 || !isset($assignableIds[$uid]) || self::normalized(['shift_date' => $date]) === null) {
                if (($s['skip'] ?? '') !== '1') {
                    $skipped++;
                }
                continue;
            }
            $coveredDates[$uid][$date] = true;
            $validShifts[] = $s;
        }

        $count   = 0;
        $updated = 0;
        foreach ($validShifts as $s) {
            if (($s['skip'] ?? '') === '1') { $skipped++; continue; }
            $userId = (int) ($s['user_id'] ?? 0);

            $date      = trim($s['date'] ?? '');
            $startTime = trim($s['start_time'] ?? '00:00');
            $endTime   = trim($s['end_time']   ?? '00:00');
            if ($date === '') { continue; }

            // Heure illisible : ligne ignorée. Sa date reste couverte, pour ne pas supprimer le shift déjà enregistré ce jour-là.
            $times = self::normalized(['start_time' => $startTime, 'end_time' => $endTime]);
            if ($times === null) { $skipped++; continue; }
            ['start_time' => $startTime, 'end_time' => $endTime] = $times;

            $timing   = ApiPayloadRules::shiftTiming($date, $startTime, $endTime);
            $duration = $timing['duration_minutes'];
            $cross    = $timing['cross_midnight'];

            $pause      = ($pauseAfter > 0 && $duration >= $pauseAfter) ? $pauseDur : 0;
            $netMinutes = $duration - $pause;

            $wage            = $wageCalc->calculate($startTime, $endTime, $shiftTypes, $netMinutes);
            $shiftTypeId     = $wage['dominant_type_id'];
            $estimatedSalary = $wage['estimated_salary'];

            $hasExact    = false;
            $tombstoneMatches = [];
            $toDeleteIds = [];
            foreach ($this->shifts->findByDate($storeId, $date) as $ex) {
                if (!empty($ex['deleted_at'])) { continue; }
                if (($ex['start_time'] ?? '') === $startTime && ($ex['end_time'] ?? '') === $endTime) {
                    $existingUserId = (int) ($ex['user_id'] ?? 0);
                    if ($existingUserId === $userId) {
                        $hasExact = true;
                    } else {
                        $existingUser = $existingUserId > 0 ? $this->users->findById($existingUserId) : null;
                        if ($existingUser !== null && !empty($existingUser['deleted_at'])) {
                            $tombstoneMatches[] = $ex;
                        } else {
                            $hasExact = true;
                        }
                    }
                }
            }

            if ($hasExact || count($tombstoneMatches) > 1) { $skipped++; continue; }

            foreach ($this->shifts->findByUserAndDate($userId, $storeId, $date) as $ex) {
                if (!empty($ex['deleted_at'])) { continue; }
                $exCross = (int) ($ex['cross_midnight'] ?? 0);
                if (($ex['start_time'] ?? '') === $startTime && ($ex['end_time'] ?? '') === $endTime) {
                    $hasExact = true;
                } elseif ($this->timeSlotsOverlap($date, $startTime, $endTime, $cross, $ex['shift_date'], $ex['start_time'] ?? '', $ex['end_time'] ?? '', $exCross)) {
                    $toDeleteIds[] = (int) $ex['id'];
                }
            }
            if ($hasExact) { $skipped++; continue; }
            foreach ($toDeleteIds as $delId) { $this->shifts->delete($delId); }

            $record = [
                'store_id'         => $storeId,
                'user_id'          => $userId,
                'shift_type_id'    => $shiftTypeId,
                'shift_date'       => $date,
                'start_time'       => $startTime,
                'end_time'         => $endTime,
                'pause_minutes'    => $pause,
                'estimated_salary' => $estimatedSalary > 0 ? $estimatedSalary : null,
                'notes'            => null,
            ];

            // Import silencieux : une notification par ligne inonderait les employés.
            if (count($tombstoneMatches) === 1) {
                $this->writer->update($tombstoneMatches[0], $record, notify: false);
                $updated++;
                continue;
            }
            if (!empty($toDeleteIds)) {
                $updated++;
            } else {
                $count++;
            }

            $this->writer->create($record, notify: false);
        }

        $obsoleteDeleted = 0;
        if (!empty($coveredDates)) {
            $allDates      = array_merge(...array_map('array_keys', $coveredDates));
            $importMinDate = min($allDates);
            $importMaxDate = max($allDates);

            foreach ($coveredDates as $uid => $datesMap) {
                foreach ($this->shifts->findByUser($uid) as $ex) {
                    if ((int) ($ex['store_id'] ?? 0) !== $storeId) { continue; }
                    $exDate = $ex['shift_date'] ?? '';
                    if ($exDate < $importMinDate || $exDate > $importMaxDate) { continue; }
                    if (!isset($datesMap[$exDate])) {
                        $this->shifts->delete((int) $ex['id']);
                        $obsoleteDeleted++;
                    }
                }
            }
        }

        $this->saveImportAliases($storeId, $validShifts);

        $this->auditLogger->log($request, 'shifts.imported', 'shift', null, [
            'store_id'         => $storeId,
            'count'            => $count,
            'updated'          => $updated,
            'skipped'          => $skipped,
            'deleted_obsolete' => $obsoleteDeleted,
        ], $storeId);
        return Response::redirect($this->base() . '/admin/shifts?success=imported&count=' . ($count + $updated));
    }

    /**
     * @param array<string, mixed> $fields date ou heures d'une ligne importée
     * @return array<string, mixed>|null null si l'une est illisible
     */
    private static function normalized(array $fields): ?array
    {
        try {
            return ShiftWriter::normalize($fields);
        } catch (ValidationException) {
            return null;
        }
    }

    /**
     * @return int[] IDs des utilisateurs membres du magasin donné.
     */
    private function storeMemberIds(int $storeId): array
    {
        return array_values(array_map(
            static fn(array $membership): int => (int) $membership['user_id'],
            array_filter(
                $this->storeUsers->findByStore($storeId),
                static fn(array $membership): bool => !array_key_exists('is_active', $membership) || (bool) $membership['is_active']
            )
        ));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function activeStoreMembers(int $storeId): array
    {
        $memberIds = array_fill_keys($this->storeMemberIds($storeId), true);
        return array_values(array_filter(
            $this->users->findAll(),
            static fn(array $user): bool => isset($memberIds[(int) $user['id']])
                && empty($user['deleted_at'])
                && (int) ($user['is_active'] ?? 1) === 1
        ));
    }

    /**
     * @param array<string, int> $aliases
     * @param list<array<string, mixed>> $storeMembers
     * @return array<string, int>
     */
    private function filterImportAliases(int $storeId, array $aliases, array $storeMembers): array
    {
        $activeIds = array_fill_keys(
            array_map(static fn(array $user): int => (int) $user['id'], $storeMembers),
            true
        );
        $valid = [];
        $ambiguous = [];
        foreach ($aliases as $name => $userId) {
            $normalizedName = mb_strtolower(trim((string) $name));
            if ($normalizedName === '' || !isset($activeIds[(int) $userId])) {
                $this->importAliases->deleteAlias($storeId, (string) $name);
                continue;
            }
            if (isset($ambiguous[$normalizedName])) {
                continue;
            }
            if (array_key_exists($normalizedName, $valid)) {
                unset($valid[$normalizedName]);
                $ambiguous[$normalizedName] = true;
                continue;
            }
            $valid[$normalizedName] = (int) $userId;
        }
        return $valid;
    }

    /**
     * Résout automatiquement le user_id de chaque entrée importée par correspondance
     * de nom, en ne matchant que sur les employés du magasin courant ($storeUsers).
     * Deux employés de magasins différents peuvent partager le même nom de famille :
     * matcher sur l'ensemble des utilisateurs de l'application ferait alors assigner
     * le shift au mauvais utilisateur (et donc apparaître un staff d'un autre magasin
     * dans les shifts / rapports journaliers de ce magasin).
     *
     * @param array<array{staff_name:string}> $entries
     * @param array $storeUsers Utilisateurs membres du magasin courant uniquement
     * @param array<string,int> $aliases Alias nom -> user_id déjà connus pour ce magasin
     * @return array Entrées enrichies du champ 'user_id'
     */
    private function resolveEntryUserIds(array $entries, array $storeUsers, array $aliases): array
    {
        $nameIndex = [];
        foreach ($storeUsers as $u) {
            if (!empty($u['deleted_at']) || (int) ($u['is_active'] ?? 1) !== 1) { continue; }
            $uid     = (int) $u['id'];
            $full    = trim(($u['last_name'] ?? '') . ' ' . ($u['first_name'] ?? ''));
            $display = trim($u['display_name'] ?? '');
            if ($full !== '') {    $nameIndex[mb_strtolower($full)][]    = $uid; }
            if ($display !== '') { $nameIndex[mb_strtolower($display)][] = $uid; }
        }

        foreach ($entries as &$e) {
            $key = mb_strtolower(trim($e['staff_name']));
            $nameMatches = array_unique($nameIndex[$key] ?? []);
            $e['user_id'] = count($nameMatches) === 1
                ? (int) reset($nameMatches)
                : (int) ($aliases[$key] ?? 0);
        }
        unset($e);

        return $entries;
    }

    private function mergeAdjacentEntries(array $entries): array
    {
        $groups = [];
        foreach ($entries as $e) {
            $key = trim($e['date']) . '|' . mb_strtolower(trim($e['staff_name']));
            $groups[$key][] = $e;
        }

        $result = [];
        foreach ($groups as $group) {
            usort($group, fn($a, $b) => strcmp($a['start_time'], $b['start_time']));
            $merged = $group[0];
            for ($i = 1; $i < count($group); $i++) {
                $cur = $group[$i];
                $prevEnd   = $merged['end_time'];
                $currStart = $cur['start_time'];
                $currEnd   = $cur['end_time'];
                if ($currStart <= $prevEnd) {
                    if ($currEnd > $prevEnd) { $merged['end_time'] = $currEnd; }
                    $mergedHours = (float) $merged['hours'];
                    $curHours    = (float) $cur['hours'];
                    $merged['hours'] = ($currStart < $prevEnd) ? (string) max($mergedHours, $curHours) : (string) round($mergedHours + $curHours, 1);
                } else {
                    $result[] = $merged;
                    $merged   = $cur;
                }
            }
            $result[] = $merged;
        }
        return $result;
    }

    private function timeSlotsOverlap(string $dateA, string $startA, string $endA, int $crossA, string $dateB, string $startB, string $endB, int $crossB): bool
    {
        $tsStartA = strtotime($dateA . ' ' . $startA);
        $tsEndA   = $crossA ? strtotime(date('Y-m-d', strtotime($dateA . ' +1 day')) . ' ' . $endA) : strtotime($dateA . ' ' . $endA);
        $tsStartB = strtotime($dateB . ' ' . $startB);
        $tsEndB   = $crossB ? strtotime(date('Y-m-d', strtotime($dateB . ' +1 day')) . ' ' . $endB) : strtotime($dateB . ' ' . $endB);
        if ($tsStartA === false || $tsEndA === false || $tsStartB === false || $tsEndB === false) { return false; }
        return $tsStartA < $tsEndB && $tsStartB < $tsEndA;
    }

    private function pruneStoreUploads(string $dir, int $keep = 5): void
    {
        $files = glob($dir . 'Upload_*');
        if ($files === false || count($files) <= $keep) { return; }
        usort($files, fn($a, $b) => filemtime($a) <=> filemtime($b));
        foreach (array_slice($files, 0, count($files) - $keep) as $old) { @unlink($old); }
    }

    private function saveImportAliases(int $storeId, array $shifts): void
    {
        foreach ($shifts as $s) {
            if (($s['skip'] ?? '0') === '1') { continue; }
            $name   = mb_strtolower(trim($s['staff_name'] ?? ''));
            $userId = (int) ($s['user_id'] ?? 0);
            if ($name === '') { continue; }
            if ($userId > 0) { $this->importAliases->upsert($storeId, $name, $userId); } else { $this->importAliases->deleteAlias($storeId, $name); }
        }
    }
}

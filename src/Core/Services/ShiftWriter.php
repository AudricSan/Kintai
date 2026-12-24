<?php

declare(strict_types=1);

namespace kintai\Core\Services;

use kintai\Contract\Event\OpenShiftClosed;
use kintai\Core\Exceptions\ValidationException;
use kintai\Core\Extension\Absences;
use kintai\Core\Extension\Events;
use kintai\Core\Repositories\ShiftRepositoryInterface;
use kintai\Core\Repositories\ShiftTypeRepositoryInterface;
use kintai\Core\Repositories\StoreRepositoryInterface;
use kintai\Core\Repositories\StoreUserRepositoryInterface;
use kintai\Core\Repositories\UserRepositoryInterface;
use kintai\Core\Validation\ApiPayloadRules;
use kintai\Core\Validation\PayloadValidator;

/**
 * Seul chemin d'écriture d'un shift depuis les écrans et l'API : formulaire, création rapide, glisser-déposer, import et API. Chacun avait sa
 * copie des règles, et elles avaient divergé (formats non contrôlés, employé non prévenu).
 *
 * L'import supprime lui-même les shifts qu'il remplace, sans notification. L'appelant garde ce qui lui est propre : accès au magasin, journal d'audit, forme de la réponse.
 */
final class ShiftWriter
{
    public function __construct(
        private readonly ShiftRepositoryInterface $shifts,
        private readonly ShiftTypeRepositoryInterface $shiftTypes,
        private readonly StoreRepositoryInterface $stores,
        private readonly StoreUserRepositoryInterface $storeUsers,
        private readonly UserRepositoryInterface $users,
        private readonly AvailabilityGuard $availabilityGuard,
        private readonly NotificationService $notifs,
    ) {}

    /**
     * Contrôle la date, les heures et la pause présentes dans $data, et les met au format enregistré.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     * @throws ValidationException
     */
    public static function normalize(array $data): array
    {
        $labels = ['shift_date' => 'date', 'start_time' => 'start_time', 'end_time' => 'end_time', 'pause_minutes' => 'pause'];
        $rules  = array_intersect_key(ApiPayloadRules::shift(), $labels);
        foreach ($labels as $field => $key) {
            $rules[$field]['label'] = __($key);
        }

        return array_merge($data, PayloadValidator::validate($data, $rules, true));
    }

    /**
     * Congé approuvé ce jour-là : l'enregistrement est refusé.
     *
     * @param array<string, mixed> $shift
     */
    public function isOnLeave(array $shift): bool
    {
        $userId = self::assignee($shift);
        $date   = (string) ($shift['shift_date'] ?? '');
        if ($userId === 0 || $date === '') {
            return false;
        }
        // Absences lues à travers les fournisseurs (Bundle::absenceProviders()) ; aucune sans bundle timeoff.
        foreach (Absences::current()->forUser($userId) as $absence) {
            if (($absence['status'] ?? '') === 'approved'
                && ($absence['start_date'] ?? '') <= $date && $date <= ($absence['end_date'] ?? '')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Corps de la réponse 409 pour une écriture en JSON (timeline, API) : congé (« error » seul, jamais forçable) ou
     * avertissement à confirmer (« error » et « code »). null si rien ne s'y oppose.
     *
     * @param array<string, mixed>      $shift  shift tel qu'il serait enregistré
     * @param array<string, mixed>|null $before shift actuel, null à la création
     * @return array{error: string, code?: string}|null
     */
    public function refusal(array $shift, ?array $before, bool $forced): ?array
    {
        if ($this->isOnLeave($shift)) {
            return ['error' => __('shift_timeoff_conflict')];
        }
        $warning = $forced ? null : $this->warning($shift, $before);
        return $warning === null ? null : ['error' => $warning['message'], 'code' => $warning['code']];
    }

    /**
     * Ce que le manager doit confirmer avant d'enregistrer : employé hors du magasin, ou qui s'est déclaré non
     * disponible. Jamais un blocage : la demande peut être renvoyée en forçant. À la modification, seul ce qui change est
     * contrôlé, pour qu'une retouche d'horaire ne redemande rien.
     *
     * @param array<string, mixed>      $shift  shift tel qu'il serait enregistré
     * @param array<string, mixed>|null $before shift actuel, null à la création
     * @return array{code: string, message: string}|null
     */
    public function warning(array $shift, ?array $before = null): ?array
    {
        return $this->membershipWarning($shift, $before) ?? $this->availabilityWarning($shift, $before);
    }

    /**
     * Le message ne nomme pas l'employé : hors du magasin, le manager n'a peut-être pas le droit de le connaître.
     *
     * @param array<string, mixed>      $shift
     * @param array<string, mixed>|null $before
     * @return array{code: string, message: string}|null
     */
    private function membershipWarning(array $shift, ?array $before = null): ?array
    {
        $userId  = self::assignee($shift);
        $storeId = (int) ($shift['store_id'] ?? 0);
        if ($userId === 0 || ($before !== null && $userId === (int) ($before['user_id'] ?? 0) && $storeId === (int) ($before['store_id'] ?? 0))) {
            return null;
        }
        $membership = $this->storeUsers->findMembership($storeId, $userId);
        if ($membership !== null && (bool) ($membership['is_active'] ?? true)) {
            return null;
        }
        return ['code' => 'not_store_member', 'message' => __('shift_not_member_conflict', [
            'store' => (string) ($this->stores->findById($storeId)['name'] ?? '#' . $storeId),
        ])];
    }

    /**
     * @param array<string, mixed>      $shift
     * @param array<string, mixed>|null $before
     * @return array{code: string, message: string}|null
     */
    private function availabilityWarning(array $shift, ?array $before): ?array
    {
        $userId = self::assignee($shift);
        $date   = (string) ($shift['shift_date'] ?? '');
        if ($userId === 0 || ($before !== null && $userId === (int) ($before['user_id'] ?? 0) && $date === (string) ($before['shift_date'] ?? ''))) {
            return null;
        }
        $weekday = $this->availabilityGuard->unavailableWeekday($userId, (int) ($shift['store_id'] ?? 0), $date);
        if ($weekday === null) {
            return null;
        }
        $days = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
        return ['code' => 'availability_conflict', 'message' => __('shift_availability_conflict', [
            'name' => $this->userName($userId), 'weekday' => __($days[$weekday - 1]), 'date' => $date,
        ])];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed> shift enregistré
     */
    public function create(array $data, bool $notify = true): array
    {
        $data = PayloadValidator::requireFields(self::normalize($data), ['shift_date', 'start_time', 'end_time']);
        $data = $this->derive($data, $data);

        $saved = $this->shifts->save($data) + $data;
        if ($notify) {
            $this->notifyAssigned($saved);
        }
        return $saved;
    }

    /**
     * @param array<string, mixed> $before  shift actuel
     * @param array<string, mixed> $changes champs modifiés seulement
     * @return array<string, mixed> shift enregistré
     */
    public function update(array $before, array $changes, ?int $actorId = null, bool $notify = true): array
    {
        $changes = self::normalize($changes);
        $changes = $this->derive($changes, array_merge($before, $changes));

        $saved = $this->shifts->save($changes + ['id' => (int) $before['id']]) + array_merge($before, $changes);

        // Shift retiré de la bourse : les bundles qui l'écoutent (shift-claim retire les candidatures en attente).
        if (!empty($before['is_open']) && empty($saved['is_open'])) {
            Events::current()->dispatch(new OpenShiftClosed($saved, $actorId > 0 ? $actorId : null));
        }
        if ($notify) {
            $this->notifyChanged($before, $saved);
        }
        return $saved;
    }

    /** @param array<string, mixed> $shift */
    public function delete(array $shift): void
    {
        $this->shifts->delete((int) $shift['id']);

        if (!empty($shift['user_id'])) {
            $date = (string) ($shift['shift_date'] ?? '');
            $this->notify((int) $shift['user_id'], 'shift_deleted', $shift, shift_day_reference($date), 0);
        }
    }

    /**
     * Ajoute à $changes les champs qui en découlent : durée, passage de minuit, bornes, type dominant, employé vide pour
     * un shift ouvert.
     *
     * @param array<string, mixed> $changes
     * @param array<string, mixed> $shift   shift complet, modifications comprises
     * @return array<string, mixed>
     */
    private function derive(array $changes, array $shift): array
    {
        if (!empty($shift['is_open'])) {
            $changes['user_id'] = null;
        } elseif (array_key_exists('user_id', $changes)) {
            $changes['user_id'] = (int) $changes['user_id'] ?: null;
        }

        $start  = substr((string) ($shift['start_time'] ?? ''), 0, 5);
        $end    = substr((string) ($shift['end_time'] ?? ''), 0, 5);
        $timing = [];
        if (array_intersect_key($changes, ['shift_date' => 1, 'start_time' => 1, 'end_time' => 1]) !== []) {
            $timing = ApiPayloadRules::shiftTiming((string) $shift['shift_date'], $start, $end);
        }
        // Type affiché (couleur, étiquette) : celui qui couvre le plus de minutes. La paie est recalculée par tranche à la
        // lecture (ShiftWageCalculator::costOf()). Un type choisi par le client de l'API est gardé.
        if (!isset($changes['shift_type_id']) && array_intersect_key($changes, ['start_time' => 1, 'end_time' => 1, 'store_id' => 1]) !== []) {
            $duration = (int) ($timing['duration_minutes'] ?? $shift['duration_minutes'] ?? 0);
            $changes['shift_type_id'] = (new ShiftWageCalculator())->calculate(
                $start,
                $end,
                $this->shiftTypes->findActive((int) ($shift['store_id'] ?? 0)),
                max(0, $duration - (int) ($shift['pause_minutes'] ?? 0)),
            )['dominant_type_id'];
        }

        return $timing + $changes;
    }

    /** @param array<string, mixed> $shift */
    private static function assignee(array $shift): int
    {
        return empty($shift['is_open']) ? max(0, (int) ($shift['user_id'] ?? 0)) : 0;
    }

    private function userName(int $userId): string
    {
        $user = $this->users->findById($userId) ?? [];
        return (string) ($user['display_name'] ?? $user['email'] ?? ('#' . $userId));
    }

    /** @param array<string, mixed> $shift */
    private function notifyAssigned(array $shift): void
    {
        $userId = self::assignee($shift);
        if ($userId > 0) {
            $this->notify($userId, 'shift_assigned', $shift, (int) ($shift['id'] ?? 0), (int) ($shift['id'] ?? 0));
        }
    }

    /**
     * Nouvel employé : shift attribué. Même employé : prévenu seulement si la date, l'horaire ou le magasin change.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private function notifyChanged(array $before, array $after): void
    {
        $userId = self::assignee($after);
        if ($userId === 0) {
            return;
        }
        if ($userId !== (int) ($before['user_id'] ?? 0)) {
            $this->notifyAssigned($after);
            return;
        }
        foreach (['shift_date', 'start_time', 'end_time', 'store_id'] as $field) {
            if ((string) ($before[$field] ?? '') !== (string) ($after[$field] ?? '')) {
                $this->notify($userId, 'shift_updated', $after, (int) $after['id'], (int) $after['id']);
                return;
            }
        }
    }

    /**
     * Le shift est déjà enregistré : un échec de notification ne doit pas transformer une action réussie en erreur 500.
     *
     * @param array<string, mixed> $shift
     * @param int                  $highlight shift à mettre en évidence dans la vue jour, 0 s'il n'existe plus
     */
    private function notify(int $userId, string $type, array $shift, int $reference, int $highlight): void
    {
        $date = (string) ($shift['shift_date'] ?? '');
        try {
            $this->notifs->notify($userId, $type, 'notif_' . $type . '_body', [
                'date'  => $date,
                'start' => substr((string) ($shift['start_time'] ?? ''), 0, 5),
                'end'   => substr((string) ($shift['end_time'] ?? ''), 0, 5),
                'store' => $this->stores->findById((int) ($shift['store_id'] ?? 0))['name'] ?? '',
            ], $reference, '/employee/shifts/day?start=' . $date . ($highlight > 0 ? '&highlight=' . $highlight : ''));
        } catch (\Throwable $e) {
            Log::warning('shift_notify_failed', ['shift_id' => $shift['id'] ?? null, 'user_id' => $userId, 'error' => $e->getMessage()]);
        }
    }
}

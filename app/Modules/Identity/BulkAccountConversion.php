<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Converting several accounts in one request.
 *
 * Deliberately not a second set of rules. Each account goes through the
 * same guard and the same conversion as it would from its own row, in its
 * own transaction, one after the other -- so a rule that depends on what
 * is left (the last administrator, the seats still free) sees the batch
 * as it stands after the accounts before it.
 *
 * An account that is refused does not stop the rest. Its name and the
 * reason go into the report, and the screen shows that report: converting
 * forty accounts and silently leaving three behind would be worse than
 * converting none.
 *
 * A batch never sets passwords. One password typed once for many people
 * is a shared secret, so an account that needs one (see
 * AccountConversion::requiresNewPassword()) is reported and left for its
 * own row, where the password is chosen for that person.
 *
 * @phpstan-type Report array{
 *     direction: 'to_client'|'to_staff',
 *     converted: list<array{id: int, name: string, role: string|null}>,
 *     skipped: list<array{id: int, name: string, reason: string}>,
 *     missing: int,
 * }
 */
class BulkAccountConversion
{
    public function __construct(
        private readonly AccountConversion $conversion,
    ) {}

    /**
     * @param  Collection<int, User>  $targets  staff accounts
     * @return Report
     */
    public function toClient(User $actor, Collection $targets, int $missing = 0): array
    {
        $report = $this->emptyReport('to_client', $missing);

        foreach ($targets as $target) {
            $reason = $this->attempt(function () use ($actor, $target): void {
                $this->conversion->guardToClient($actor, $target);
                $this->conversion->toClient($target, $actor);
            });

            $report = $this->record($report, $target, $reason);
        }

        return $report;
    }

    /**
     * @param  Collection<int, User>  $targets  client accounts
     * @param  array<int, int>  $roles  role id by account id; an account
     *                                  that is not named gets $defaultRoleId
     * @param  list<int>  $assignedClients  given to every account whose
     *                                      role is client-scoped
     * @return Report
     */
    public function toStaff(
        User $actor,
        Collection $targets,
        int $defaultRoleId,
        array $roles = [],
        array $assignedClients = [],
        int $missing = 0,
    ): array {
        $report = $this->emptyReport('to_staff', $missing);

        foreach ($targets as $target) {
            $roleId = $roles[$target->id] ?? $defaultRoleId;

            $reason = $this->conversion->requiresNewPassword($target)
                ? __('Needs a password. Convert this account on its own to set one.')
                : $this->attempt(function () use ($actor, $target, $roleId, $assignedClients): void {
                    $this->conversion->guardToStaff($actor, $target);
                    $this->conversion->toStaff(
                        $target,
                        $roleId,
                        // Nobody is their own assigned client.
                        array_values(array_diff($assignedClients, [$target->id])),
                    );
                });

            $report = $this->record($report, $target, $reason);
        }

        return $report;
    }

    /**
     * Run one conversion and return why it was refused, or null.
     *
     * A 403 or 404 from a guard is reported in the same words: which of
     * the two it was is exactly what the guard chose not to say.
     */
    private function attempt(callable $convert): ?string
    {
        try {
            $convert();
        } catch (ValidationException $e) {
            return (string) collect($e->errors())->flatten()->first();
        } catch (HttpExceptionInterface) {
            return __('You are not allowed to convert this account.');
        }

        return null;
    }

    /**
     * @param  'to_client'|'to_staff'  $direction
     * @return Report
     */
    private function emptyReport(string $direction, int $missing): array
    {
        return ['direction' => $direction, 'converted' => [], 'skipped' => [], 'missing' => $missing];
    }

    /**
     * @param  Report  $report
     * @return Report
     */
    private function record(array $report, User $target, ?string $reason): array
    {
        if ($reason !== null) {
            $report['skipped'][] = ['id' => $target->id, 'name' => $target->name, 'reason' => $reason];

            return $report;
        }

        $report['converted'][] = [
            'id' => $target->id,
            'name' => $target->name,
            // Only a promotion reloads the role; after a demotion the
            // relation still holds the one they had.
            'role' => $report['direction'] === 'to_staff' ? $target->role?->name : null,
        ];

        return $report;
    }
}

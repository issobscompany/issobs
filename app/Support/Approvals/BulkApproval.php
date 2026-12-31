<?php

namespace App\Support\Approvals;

use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Approves the ticked items of /approvals, any number of sections at once.
 *
 *  - Only what is waiting for this user in that section NOW is approved: the ids are put
 *    through the same query that lists the section, and each record is checked again when it
 *    is locked. Items somebody else decided meanwhile are left out and counted.
 *  - Every id is resolved before the first approval, so an item approved at branch review here
 *    is never carried on to Finance approval by the same click.
 *  - Each item is saved on its own: one that cannot be approved does not undo the others.
 */
final class BulkApproval
{
    /**
     * @param  array<string, int[]>  $picked  section key => record ids
     * @return array{done: array<string, int>, total: int, gone: int, failed: list<string>}
     */
    public static function run(User $user, array $picked): array
    {
        $inbox = ApprovalInbox::for($user);
        $work = [];
        $gone = 0;
        foreach ($picked as $key => $ids) {
            $ids = array_values(array_unique(array_filter(array_map('intval', (array) $ids))));
            $records = $inbox->waiting((string) $key, $ids);
            $gone += count($ids) - $records->count();
            if ($records->isNotEmpty()) {
                $work[$key] = $records;
            }
        }

        $done = [];
        $failed = [];
        foreach ($work as $key => $records) {
            [$type, $stage] = explode('.', $key, 2);
            $label = ApprovalInbox::TYPE_LABELS[$type];
            foreach ($records as $record) {
                try {
                    if (self::approve($type, $stage, $record, $user)) {
                        $done[$label] = ($done[$label] ?? 0) + 1;
                    } else {
                        $gone++;
                    }
                } catch (ValidationException $e) {
                    $failed[] = $label . ' #' . $record->getKey() . ': ' . collect($e->errors())->flatten()->first();
                } catch (\Throwable $e) {
                    report($e);
                    $failed[] = $label . ' #' . $record->getKey() . ': could not be approved, open it to see why.';
                }
            }
        }

        return ['done' => $done, 'total' => array_sum($done), 'gone' => $gone, 'failed' => $failed];
    }

    private static function approve(string $type, string $stage, $record, User $user): bool
    {
        return match ($type) {
            'receipt' => $stage === 'branch' ? RecordApproval::receiptBranch($record, $user) : RecordApproval::receiptHeadOffice($record, $user),
            'client' => $stage === 'branch' ? RecordApproval::clientBranch($record, $user) : RecordApproval::clientHeadOffice($record, $user),
            'employee' => $stage === 'branch' ? RecordApproval::employeeBranch($record, $user) : RecordApproval::employeeHeadOffice($record, $user),
            'start_date' => \App\Support\Attendance\StartDates::confirm($record, $user),
            default => RecordApproval::staged($record, $stage === 'finance' ? 3 : 2, $user),
        };
    }
}

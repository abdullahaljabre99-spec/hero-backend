<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * F-04 — database-level backstops for the leave balance ledger (the application locks and is
 * idempotent; these make a double reservation impossible even if a code path forgets to).
 *
 *  1. UNIQUE (leave_balance_account_id, entry_type, source_type, source_id): one ledger entry per
 *     account / entry type / source request. Entries without a source (opening, entitlement,
 *     manual adjustments) have NULL source columns and are unaffected, because NULLs never collide
 *     in a MySQL or SQLite unique index.
 *  2. MySQL 8 only: CHECK (reserved_days >= 0 AND used_days >= 0) on the running totals.
 *
 * Safe on an existing database: nothing is rewritten or deleted. If historical rows already violate a
 * rule the migration STOPS with an explanatory error before changing anything, so the data can be
 * reviewed instead of being silently altered.
 */
return new class extends Migration
{
    private const UNIQUE = 'lbe_account_type_source_unique';

    private const CHECK = 'chk_lba_nonnegative_totals';

    public function up(): void
    {
        $duplicates = DB::table('leave_balance_entries')
            ->whereNotNull('source_type')
            ->whereNotNull('source_id')
            ->select('leave_balance_account_id', 'entry_type', 'source_type', 'source_id')
            ->groupBy('leave_balance_account_id', 'entry_type', 'source_type', 'source_id')
            ->havingRaw('COUNT(*) > 1')
            ->count();

        if ($duplicates > 0) {
            throw new RuntimeException(
                "Cannot add {$this->unique()}: {$duplicates} group(s) of duplicate ledger entries exist "
                .'(same account, entry type and source request). Review leave_balance_entries and reverse the duplicates '
                .'with compensating entries before re-running this migration. No data was changed.'
            );
        }

        if (DB::getDriverName() === 'mysql') {
            $negative = DB::table('leave_balance_accounts')->where(fn ($q) => $q->where('reserved_days', '<', 0)->orWhere('used_days', '<', 0))->count();
            if ($negative > 0) {
                throw new RuntimeException('Cannot add '.self::CHECK.": {$negative} account(s) have negative reserved/used totals. Reconcile them first. No data was changed.");
            }
        }

        Schema::table('leave_balance_entries', function ($table) {
            $table->unique(['leave_balance_account_id', 'entry_type', 'source_type', 'source_id'], self::UNIQUE);
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE leave_balance_accounts ADD CONSTRAINT '.self::CHECK.' CHECK (reserved_days >= 0 AND used_days >= 0)');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE leave_balance_accounts DROP CONSTRAINT '.self::CHECK);
        }

        Schema::table('leave_balance_entries', function ($table) {
            $table->dropUnique(self::UNIQUE);
        });
    }

    private function unique(): string
    {
        return self::UNIQUE;
    }
};

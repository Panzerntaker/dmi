<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

// Model AuditLog append-only (delete() ditolak); prune lewat query builder langsung.
class PruneAuditLogs extends Command
{
    protected $signature = 'audit:prune {--days=365 : Hapus log lebih tua dari N hari}';

    protected $description = 'Hapus audit_logs lebih tua dari batas retensi';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $deleted = DB::table('audit_logs')->where('created_at', '<', now()->subDays($days))->delete();
        $this->info("audit:prune deleted={$deleted} days={$days}");

        return self::SUCCESS;
    }
}

<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Certificate;
use App\Models\Inquiry;
use App\Models\Program;
use App\Models\Registration;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * Panel admin web — domain dashboard (TODO100 #21: pecahan dari Web\AdminController, nol perubahan perilaku).
 */
class DashboardController extends Controller
{
    public function dashboard(): View
    {
        return view('admin.dashboard', [
            'counts' => [
                'registrations' => Registration::query()->count(),
                'pending' => Registration::query()->where('status', Registration::STATUS_PENDING)->count(),
                'certificates' => Certificate::query()->where('status', Certificate::STATUS_ACTIVE)->count(),
                'certificates_total' => Certificate::query()->count(),
                'inquiries' => Inquiry::query()->where('status', Inquiry::STATUS_NEW)->count(),
                'programs' => Program::query()->where('active', true)->count(),
            ],
            'revenue' => (int) Registration::query()
                ->where('status', Registration::STATUS_PAID)
                ->sum('total_price'),
            'latestRegistrations' => Registration::query()->latest('created_at')->limit(6)->get(),
            'latestInquiries' => Inquiry::query()->latest('created_at')->limit(5)->get(),
        ]);
    }

    public function auditLog(Request $request): View
    {
        $q = trim(is_string($request->query('q')) ? (string) $request->query('q') : '');
        $action = trim(is_string($request->query('action')) ? (string) $request->query('action') : '');

        $logs = AuditLog::query()
            ->when($q !== '', function ($query) use ($q): void {
                $needle = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q).'%';
                $query->where(function ($sub) use ($needle): void {
                    $sub->whereRaw("actor_email LIKE ? ESCAPE '!'", [$needle])
                        ->orWhereRaw("target_id LIKE ? ESCAPE '!'", [$needle])
                        ->orWhereRaw("action LIKE ? ESCAPE '!'", [$needle]);
                });
            })
            ->when($action !== '', fn ($query) => $query->where('action', $action))
            ->orderByDesc('id')
            ->limit(200)
            ->get();

        $actions = AuditLog::query()
            ->select('action')
            ->distinct()
            ->orderBy('action')
            ->pluck('action');

        return view('admin.audit', [
            'logs' => $logs,
            'q' => $q,
            'action' => $action,
            'actions' => $actions,
        ]);
    }

}
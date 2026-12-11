<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\Inquiry;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Panel admin web — domain inquiry (TODO100 #21: pecahan dari Web\AdminController, nol perubahan perilaku).
 */
class InquiryAdminController extends Controller
{
    public function inquiries(Request $request): View
    {
        $status = trim(is_string($request->query('status')) ? (string) $request->query('status') : '');
        $query = Inquiry::query();

        if (in_array($status, Inquiry::STATUSES, true)) {
            $query->where('status', $status);
        }

        $inquiryStatusCounts = Inquiry::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();

        return view('admin.inquiries', [
            'inquiries' => $query->orderByDesc('created_at')->paginate(20)->withQueryString(),
            'statuses' => Inquiry::STATUSES,
            'status' => $status,
            'inquiryCounts' => [
                'all' => array_sum($inquiryStatusCounts),
                'new' => (int) ($inquiryStatusCounts[Inquiry::STATUS_NEW] ?? 0),
                'in_progress' => (int) ($inquiryStatusCounts[Inquiry::STATUS_IN_PROGRESS] ?? 0),
                'resolved' => (int) ($inquiryStatusCounts[Inquiry::STATUS_RESOLVED] ?? 0),
            ],
            'admins' => Admin::query()->orderBy('created_at')->get(),
        ]);
    }

    public function updateInquiry(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(Inquiry::STATUSES)],
        ]);

        $inquiry = Inquiry::query()->findOrFail($id);
        $inquiry->status = $data['status'];
        $inquiry->save();

        return back()->with('status', 'Pesan '.$inquiry->id.' ditandai '.$data['status'].'.');
    }

}
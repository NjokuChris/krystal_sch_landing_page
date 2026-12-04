<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\DemoRequest;
use App\Models\Organisation;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AdminDashboardController extends Controller
{
    /**
     * Main admin dashboard — overview stats + recent activity.
     */
    public function index(): Response
    {
        $stats = $this->buildStats();
        $recentActivity = $this->recentActivity(30);
        $demoRequestsBreakdown = $this->demoRequestsBreakdown();
        $registrationTrend = $this->registrationTrend();
        $latestSchools = $this->latestSchools(6);

        return Inertia::render('admin/dashboard', compact(
            'stats',
            'recentActivity',
            'demoRequestsBreakdown',
            'registrationTrend',
            'latestSchools',
        ));
    }

    /**
     * Paginated enrolled schools (organisations) list with search, filters, and payment details.
     */
    public function schools(Request $request): Response
    {
        $search = trim((string) $request->input('search', ''));
        $status = (string) $request->input('status', '');
        $plan   = (string) $request->input('plan', '');

        $schools = Organisation::query()
            ->with([
                'user:id,name,email',
                'payments' => fn ($q) => $q->latest(),
            ])
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($sub) use ($search) {
                    $sub->where('school_name', 'like', "%{$search}%")
                        ->orWhere('subdomain', 'like', "%{$search}%")
                        ->orWhere('custom_domain', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%")
                        ->orWhere('city', 'like', "%{$search}%")
                        ->orWhere('state', 'like', "%{$search}%")
                        ->orWhereHas('user', fn ($uq) => $uq
                            ->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%"));
                });
            })
            ->when($status !== '', fn ($q) => $q->where('status', $status))
            ->when($plan !== '', fn ($q) => $q->where('plan', $plan))
            ->latest()
            ->paginate(15)
            ->withQueryString()
            ->through(function (Organisation $org) {
                $totalPaid = (float) $org->payments
                    ->where('status', Payment::STATUS_PAID)
                    ->sum('amount');

                $outstanding = (float) $org->payments
                    ->whereIn('status', [
                        Payment::STATUS_PENDING,
                        Payment::STATUS_PENDING_VERIFICATION,
                        Payment::STATUS_UNPAID,
                    ])
                    ->sum('amount');

                return [
                    'id'                  => $org->id,
                    'school_name'         => $org->school_name,
                    'subdomain'           => $org->subdomain,
                    'custom_domain'       => $org->custom_domain,
                    'portal_url'          => 'https://'.($org->custom_domain ?: ($org->subdomain ?: 'school').'.krystalschool.com.ng'),
                    'school_type'         => $org->school_type,
                    'plan'                => $org->plan,
                    'billing_cycle'       => $org->billing_cycle,
                    'payment_method'      => $org->payment_method,
                    'address'             => $org->address,
                    'city'                => $org->city,
                    'state'               => $org->state,
                    'phone'               => $org->phone,
                    'website'             => $org->website,
                    'student_count'       => $org->student_count,
                    'status'              => $org->status,
                    'created_at'          => $org->created_at->toISOString(),
                    'total_paid'          => $totalPaid,
                    'outstanding_balance' => $outstanding,
                    'owner'               => $org->user ? [
                        'id'    => $org->user->id,
                        'name'  => $org->user->name,
                        'email' => $org->user->email,
                    ] : null,
                    'payments'            => $org->payments->take(10)->map(fn (Payment $p) => [
                        'id'                 => $p->id,
                        'reference'          => $p->reference,
                        'provider'           => $p->provider,
                        'provider_reference' => $p->provider_reference,
                        'amount'             => $p->amount,
                        'status'             => $p->status,
                        'channel'            => $p->channel,
                        'description'        => $p->description,
                        'due_at'             => $p->due_at?->toISOString(),
                        'paid_at'            => $p->paid_at?->toISOString(),
                        'created_at'         => $p->created_at->toISOString(),
                    ])->values(),
                ];
            });

        $summary = [
            'total_schools'   => Organisation::count(),
            'active_schools'  => Organisation::where('status', 'active')->count(),
            'pending_schools' => Organisation::whereIn('status', ['pending_payment', 'pending_verification'])->count(),
            'total_revenue'   => (float) Payment::where('status', Payment::STATUS_PAID)->sum('amount'),
        ];

        return Inertia::render('admin/schools', compact('schools', 'summary', 'search', 'status', 'plan'));
    }

    /**
     * Quick status update for an enrolled school.
     */
    public function updateSchoolStatus(Request $request, Organisation $organisation): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string', 'in:active,pending_payment,pending_verification,suspended'],
        ]);

        $organisation->update(['status' => $validated['status']]);

        ActivityLog::record(
            event: 'school_status_update',
            description: "Admin {$request->user()->name} updated {$organisation->school_name} status to {$validated['status']}.",
            userId: $request->user()->id,
            subjectType: Organisation::class,
            subjectId: $organisation->id,
        );

        return back()->with('status', "{$organisation->school_name} status updated to ".str_replace('_', ' ', $validated['status']).'.');
    }

    /**
     * Update an enrolled school's details (plan, domain, student count, status).
     */
    public function updateSchool(Request $request, Organisation $organisation): RedirectResponse
    {
        if ($request->filled('custom_domain')) {
            $cleaned = strtolower(trim((string) $request->input('custom_domain')));
            $cleaned = preg_replace('#^https?://#i', '', $cleaned);
            $cleaned = rtrim(explode('/', $cleaned)[0], '/');
            $request->merge(['custom_domain' => $cleaned]);
        }

        $validated = $request->validate([
            'school_name'   => ['required', 'string', 'max:255'],
            'subdomain'     => ['nullable', 'string', 'max:100', 'regex:/^[a-zA-Z0-9-]+$/'],
            'custom_domain' => ['nullable', 'string', 'max:255', 'regex:/^(?:[a-zA-Z0-9-]+\.)+[a-zA-Z]{2,}$/'],
            'plan'          => ['required', 'string', 'in:standard,premium,enterprise'],
            'billing_cycle' => ['required', 'string', 'in:termly,yearly'],
            'student_count' => ['nullable', 'integer', 'min:1'],
            'status'        => ['required', 'string', 'in:active,pending_payment,pending_verification,suspended'],
        ]);

        $organisation->update([
            'school_name'   => $validated['school_name'],
            'subdomain'     => ! empty($validated['subdomain']) ? strtolower($validated['subdomain']) : $organisation->subdomain,
            'custom_domain' => $validated['custom_domain'] ?: null,
            'plan'          => $validated['plan'],
            'billing_cycle' => $validated['billing_cycle'],
            'student_count' => $validated['student_count'] ?? null,
            'status'        => $validated['status'],
        ]);

        ActivityLog::record(
            event: 'school_updated',
            description: "Admin {$request->user()->name} updated enrollment details for {$organisation->school_name}.",
            userId: $request->user()->id,
            subjectType: Organisation::class,
            subjectId: $organisation->id,
        );

        return back()->with('status', "Updated enrollment details for {$organisation->school_name}.");
    }

    /**
     * Paginated users list with search.
     */
    public function users(Request $request): Response
    {
        $search = $request->input('search', '');

        $users = User::query()
            ->when($search, fn ($q) => $q->where('name', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%"))
            ->withCount('activityLogs')
            ->latest()
            ->paginate(20)
            ->withQueryString()
            ->through(fn (User $u) => [
                'id'                 => $u->id,
                'name'               => $u->name,
                'email'              => $u->email,
                'is_admin'           => $u->is_admin,
                'email_verified_at'  => $u->email_verified_at?->toISOString(),
                'created_at'         => $u->created_at->toISOString(),
                'activity_logs_count'=> $u->activity_logs_count,
            ]);

        return Inertia::render('admin/users', compact('users', 'search'));
    }

    /**
     * Paginated demo requests list with search + status filter.
     */
    public function demoRequests(Request $request): Response
    {
        $search = $request->input('search', '');
        $status = $request->input('status', '');

        $demoRequests = DemoRequest::query()
            ->when($search, fn ($q) => $q
                ->where('full_name', 'like', "%{$search}%")
                ->orWhere('school_name', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%"))
            ->when($status, fn ($q) => $q->where('status', $status))
            ->latest()
            ->paginate(20)
            ->withQueryString();

        return Inertia::render('admin/demo-requests', compact('demoRequests', 'search', 'status'));
    }

    /**
     * Update a demo request status.
     */
    public function updateDemoRequestStatus(Request $request, DemoRequest $demoRequest)
    {
        $request->validate(['status' => ['required', 'in:new,contacted,converted,closed']]);

        $demoRequest->update(['status' => $request->status]);

        ActivityLog::record(
            event: 'demo_request_status_update',
            description: "Admin updated demo request #{$demoRequest->id} ({$demoRequest->school_name}) status to {$request->status}.",
            userId: $request->user()->id,
            subjectType: DemoRequest::class,
            subjectId: $demoRequest->id,
        );

        return back();
    }

    /**
     * Toggle admin status for a user.
     */
    public function toggleAdmin(Request $request, User $user)
    {
        // Prevent admin from removing their own admin access
        if ($user->id === $request->user()->id) {
            return back()->withErrors(['error' => 'You cannot change your own admin status.']);
        }

        $user->update(['is_admin' => ! $user->is_admin]);

        $action = $user->is_admin ? 'granted admin access to' : 'revoked admin access from';

        ActivityLog::record(
            event: 'admin_toggle',
            description: "Admin {$request->user()->name} {$action} {$user->name}.",
            userId: $request->user()->id,
            subjectType: User::class,
            subjectId: $user->id,
        );

        return back();
    }

    /**
     * Full paginated activity log with optional filters.
     */
    public function activityLog(Request $request): Response
    {
        $event  = $request->input('event', '');
        $userId = $request->input('user_id', '');

        $logs = ActivityLog::with('user:id,name,email')
            ->when($event, fn ($q) => $q->where('event', $event))
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->latest()
            ->paginate(50)
            ->withQueryString()
            ->through(fn (ActivityLog $log) => [
                'id'           => $log->id,
                'event'        => $log->event,
                'description'  => $log->description,
                'ip_address'   => $log->ip_address,
                'icon'         => ActivityLog::iconFor($log->event),
                'color'        => ActivityLog::colorFor($log->event),
                'properties'   => $log->properties,
                'created_at'   => $log->created_at->toISOString(),
                'user'         => $log->user ? [
                    'id'    => $log->user->id,
                    'name'  => $log->user->name,
                    'email' => $log->user->email,
                ] : null,
            ]);

        $eventTypes = ActivityLog::select('event')
            ->distinct()
            ->orderBy('event')
            ->pluck('event');

        $users = User::select('id', 'name', 'email')->orderBy('name')->get();

        return Inertia::render('admin/activity-log', compact('logs', 'eventTypes', 'users', 'event', 'userId'));
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    private function buildStats(): array
    {
        $now   = now();
        $today = $now->copy()->startOfDay();

        return [
            'total_users'             => User::count(),
            'users_today'             => User::whereDate('created_at', $today)->count(),
            'users_this_week'         => User::where('created_at', '>=', $now->copy()->subDays(7))->count(),
            'admin_users'             => User::where('is_admin', true)->count(),
            'total_schools'           => Organisation::count(),
            'active_schools'          => Organisation::where('status', 'active')->count(),
            'pending_schools'         => Organisation::whereIn('status', ['pending_payment', 'pending_verification'])->count(),
            'schools_today'           => Organisation::whereDate('created_at', $today)->count(),
            'total_revenue'           => (float) Payment::where('status', Payment::STATUS_PAID)->sum('amount'),
            'pending_revenue'         => (float) Payment::whereIn('status', [
                Payment::STATUS_PENDING,
                Payment::STATUS_PENDING_VERIFICATION,
                Payment::STATUS_UNPAID,
            ])->sum('amount'),
            'total_demo_requests'     => DemoRequest::count(),
            'new_demo_requests'       => DemoRequest::where('status', 'new')->count(),
            'converted_demo_requests' => DemoRequest::where('status', 'converted')->count(),
            'total_activity_logs'     => ActivityLog::count(),
            'activity_today'          => ActivityLog::whereDate('created_at', $today)->count(),
            'logins_today'            => ActivityLog::where('event', 'login')->whereDate('created_at', $today)->count(),
        ];
    }

    private function latestSchools(int $limit = 6): array
    {
        return Organisation::with([
            'user:id,name,email',
            'payments',
        ])
            ->latest()
            ->limit($limit)
            ->get()
            ->map(function (Organisation $org) {
                $totalPaid = (float) $org->payments->where('status', Payment::STATUS_PAID)->sum('amount');
                $outstanding = (float) $org->payments->whereIn('status', [
                    Payment::STATUS_PENDING,
                    Payment::STATUS_PENDING_VERIFICATION,
                    Payment::STATUS_UNPAID,
                ])->sum('amount');

                return [
                    'id'                  => $org->id,
                    'school_name'         => $org->school_name,
                    'portal_url'          => 'https://'.($org->custom_domain ?: ($org->subdomain ?: 'school').'.krystalschool.com.ng'),
                    'plan'                => $org->plan,
                    'billing_cycle'       => $org->billing_cycle,
                    'status'              => $org->status,
                    'student_count'       => $org->student_count ?? 100,
                    'total_paid'          => $totalPaid,
                    'outstanding_balance' => $outstanding,
                    'owner_name'          => $org->user?->name ?? '—',
                    'owner_email'         => $org->user?->email ?? '—',
                    'created_at'          => $org->created_at->toISOString(),
                ];
            })
            ->toArray();
    }

    private function recentActivity(int $limit = 30): array
    {
        return ActivityLog::with('user:id,name,email')
            ->latest()
            ->limit($limit)
            ->get()
            ->map(fn (ActivityLog $log) => [
                'id'          => $log->id,
                'event'       => $log->event,
                'description' => $log->description,
                'icon'        => ActivityLog::iconFor($log->event),
                'color'       => ActivityLog::colorFor($log->event),
                'ip_address'  => $log->ip_address,
                'created_at'  => $log->created_at->toISOString(),
                'user'        => $log->user ? [
                    'id'    => $log->user->id,
                    'name'  => $log->user->name,
                    'email' => $log->user->email,
                ] : null,
            ])
            ->toArray();
    }

    private function demoRequestsBreakdown(): array
    {
        return DemoRequest::selectRaw('status, COUNT(*) as count')
            ->groupBy('status')
            ->pluck('count', 'status')
            ->toArray();
    }

    private function registrationTrend(): array
    {
        // Last 14 days, one entry per day
        return User::selectRaw('DATE(created_at) as date, COUNT(*) as count')
            ->where('created_at', '>=', now()->subDays(13)->startOfDay())
            ->groupBy('date')
            ->orderBy('date')
            ->get()
            ->map(fn ($row) => ['date' => $row->date, 'count' => (int) $row->count])
            ->toArray();
    }
}

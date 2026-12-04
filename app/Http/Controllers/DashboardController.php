<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\DemoRequest;
use App\Models\Payment;
use App\Models\User;
use App\Services\Payments\FlutterwaveService;
use App\Services\Payments\PaystackService;
use App\Services\Payments\PricingCalculator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function index(Request $request): Response|RedirectResponse
    {
        $user = $request->user();

        if (! $user->organisation && ! $user->is_admin) {
            return redirect()->route('organisation.create');
        }

        // ── School Client Dashboard (non-admin) ───────────────────────
        // Strictly scoped to this user's own organisation and activity only.
        if (! $user->is_admin) {
            $org = $user->organisation;

            $recentPayments = $org
                ? Payment::where('organisation_id', $org->id)
                    ->latest()
                    ->limit(5)
                    ->get()
                    ->map(fn (Payment $p) => [
                        'id'          => $p->id,
                        'reference'   => $p->reference,
                        'provider'    => $p->provider,
                        'amount'      => $p->amount,
                        'status'      => $p->status,
                        'description' => $p->description,
                        'due_at'      => $p->due_at?->toISOString(),
                        'paid_at'     => $p->paid_at?->toISOString(),
                        'created_at'  => $p->created_at->toISOString(),
                    ])
                : [];

            $totalPaid = $org
                ? (float) Payment::where('organisation_id', $org->id)
                    ->where('status', Payment::STATUS_PAID)
                    ->sum('amount')
                : 0.0;

            $schoolSummary = $org ? [
                'school_name'         => $org->school_name,
                'portal_url'          => 'https://'.($org->custom_domain ?: ($org->subdomain ?: 'school').'.krystalschool.com.ng'),
                'school_type'         => $org->school_type,
                'plan'                => $org->plan,
                'billing_cycle'       => $org->billing_cycle,
                'status'              => $org->status,
                'student_count'       => $org->student_count ?? 0,
                'outstanding_balance' => $org->outstandingBalance(),
                'total_paid'          => $totalPaid,
            ] : null;

            $recentActivity = ActivityLog::where('user_id', $user->id)
                ->latest()
                ->limit(15)
                ->get()
                ->map(fn (ActivityLog $log) => [
                    'id'          => $log->id,
                    'event'       => $log->event,
                    'description' => $log->description,
                    'icon'        => ActivityLog::iconFor($log->event),
                    'color'       => ActivityLog::colorFor($log->event),
                    'ip_address'  => $log->ip_address,
                    'created_at'  => $log->created_at->toISOString(),
                    'user'        => null,
                ]);

            return Inertia::render('dashboard', [
                'isAdminView'         => false,
                'schoolSummary'       => $schoolSummary,
                'recentPayments'      => $recentPayments,
                'recentActivity'      => $recentActivity,
                'stats'               => null,
                'recentLogins'        => [],
                'recentRegistrations' => [],
                'activityTrend'       => [],
            ]);
        }

        // ── Platform Admin Dashboard ──────────────────────────────────
        $now   = now();
        $today = $now->copy()->startOfDay();

        // ── Stats ─────────────────────────────────────────────────────
        $stats = [
            'total_users'         => User::count(),
            'new_users_today'     => User::whereDate('created_at', $today)->count(),
            'new_users_week'      => User::where('created_at', '>=', $now->copy()->subDays(6)->startOfDay())->count(),
            'logins_today'        => ActivityLog::where('event', 'login')->whereDate('created_at', $today)->count(),
            'registrations_today' => ActivityLog::where('event', 'register')->whereDate('created_at', $today)->count(),
            'total_demo_requests' => DemoRequest::count(),
            'new_demo_requests'   => DemoRequest::where('status', 'new')->count(),
            'total_events_today'  => ActivityLog::whereDate('created_at', $today)->count(),
        ];

        // ── Recent activity feed (last 40 events) ─────────────────────
        $recentActivity = ActivityLog::with('user:id,name,email')
            ->latest()
            ->limit(40)
            ->get()
            ->map(fn (ActivityLog $log) => [
                'id'          => $log->id,
                'event'       => $log->event,
                'description' => $log->description,
                'icon'        => ActivityLog::iconFor($log->event),
                'color'       => ActivityLog::colorFor($log->event),
                'ip_address'  => $log->ip_address,
                'created_at'  => $log->created_at->toISOString(),
                'user'        => $log->user
                    ? ['id' => $log->user->id, 'name' => $log->user->name, 'email' => $log->user->email]
                    : null,
            ]);

        // ── Recent logins (last 10) ────────────────────────────────────
        $recentLogins = ActivityLog::with('user:id,name,email')
            ->where('event', 'login')
            ->latest()
            ->limit(10)
            ->get()
            ->map(fn (ActivityLog $log) => [
                'id'         => $log->id,
                'ip_address' => $log->ip_address,
                'created_at' => $log->created_at->toISOString(),
                'user'       => $log->user
                    ? ['id' => $log->user->id, 'name' => $log->user->name, 'email' => $log->user->email]
                    : null,
            ]);

        // ── Recent registrations (last 10) ────────────────────────────
        $recentRegistrations = User::latest()
            ->limit(10)
            ->get(['id', 'name', 'email', 'created_at'])
            ->map(fn (User $u) => [
                'id'         => $u->id,
                'name'       => $u->name,
                'email'      => $u->email,
                'created_at' => $u->created_at->toISOString(),
            ]);

        // ── 7-day activity trend ──────────────────────────────────────
        $activityTrend = ActivityLog::selectRaw('DATE(created_at) as date, COUNT(*) as count')
            ->where('created_at', '>=', $now->copy()->subDays(6)->startOfDay())
            ->groupBy('date')
            ->orderBy('date')
            ->get()
            ->map(fn ($row) => ['date' => $row->date, 'count' => (int) $row->count]);

        return Inertia::render('dashboard', [
            'isAdminView'         => true,
            'schoolSummary'       => null,
            'recentPayments'      => [],
            'stats'               => $stats,
            'recentActivity'      => $recentActivity,
            'recentLogins'        => $recentLogins,
            'recentRegistrations' => $recentRegistrations,
            'activityTrend'       => $activityTrend,
        ]);
    }

    public function history(Request $request): Response|RedirectResponse
    {
        if (! $request->user()->organisation && ! $request->user()->is_admin) {
            return redirect()->route('organisation.create');
        }

        $logs = ActivityLog::where('user_id', $request->user()->id)
            ->latest()
            ->paginate(20)
            ->through(fn (ActivityLog $log) => [
                'id'          => $log->id,
                'event'       => $log->event,
                'description' => $log->description,
                'ip_address'  => $log->ip_address,
                'created_at'  => $log->created_at->toISOString(),
            ]);

        return Inertia::render('history', compact('logs'));
    }

    public function bills(
        Request $request,
        PaystackService $paystack,
        FlutterwaveService $flutterwave,
        PricingCalculator $pricing
    ): Response|RedirectResponse {
        if (! $request->user()->organisation && ! $request->user()->is_admin) {
            return redirect()->route('organisation.create');
        }

        $organisation = $request->user()->organisation;

        $paymentsQuery = $organisation
            ? Payment::where('organisation_id', $organisation->id)
            : Payment::with('organisation:id,school_name');

        $payments = $paymentsQuery
            ->latest()
            ->limit(30)
            ->get()
            ->map(fn (Payment $p) => [
                'id'                 => $p->id,
                'reference'          => $p->reference,
                'provider'           => $p->provider,
                'provider_reference' => $p->provider_reference,
                'plan'               => $p->plan,
                'billing_cycle'      => $p->billing_cycle,
                'student_count'      => $p->student_count,
                'amount'             => $p->amount,
                'currency'           => $p->currency,
                'status'             => $p->status,
                'channel'            => $p->channel,
                'description'        => $p->description,
                'due_at'             => $p->due_at?->toISOString(),
                'paid_at'            => $p->paid_at?->toISOString(),
                'created_at'         => $p->created_at->toISOString(),
                'is_payable_online'  => $p->isPayableOnline(),
                'school_name'        => $organisation?->school_name ?? $p->organisation?->school_name,
            ]);

        $outstandingBalance = $organisation ? $organisation->outstandingBalance() : 0.0;

        $planCalculation = $organisation
            ? $pricing->calculate($organisation->plan, $organisation->billing_cycle, $organisation->student_count)
            : null;

        $gateways = [
            'paystack'    => $paystack->isConfigured(),
            'flutterwave' => $flutterwave->isConfigured(),
        ];

        $bankTransfer = config('services.bank_transfer');

        return Inertia::render('bills', compact(
            'organisation',
            'payments',
            'outstandingBalance',
            'planCalculation',
            'gateways',
            'bankTransfer',
        ));
    }
}

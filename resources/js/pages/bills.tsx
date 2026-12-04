import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import {
    AlertCircle,
    Building2,
    CheckCircle2,
    Clock,
    CreditCard,
    ExternalLink,
    Loader2,
    Receipt,
    ShieldCheck,
    Wallet,
} from 'lucide-react';
import { useState } from 'react';

interface Organisation {
    id: number;
    school_name: string;
    subdomain?: string | null;
    school_type: string;
    plan: string;
    billing_cycle: string;
    payment_method?: string | null;
    status: string;
    student_count: number | null;
}

interface PaymentRecord {
    id: number;
    reference: string;
    provider: string;
    provider_reference: string | null;
    plan: string;
    billing_cycle: string;
    student_count: number;
    amount: number;
    currency: string;
    status: string;
    channel: string | null;
    description: string | null;
    due_at: string | null;
    paid_at: string | null;
    created_at: string;
    is_payable_online: boolean;
    school_name?: string | null;
}

interface PlanCalculation {
    rate_per_student: number;
    student_count: number;
    billing_cycle: string;
    subtotal: number;
    discount: number;
    total: number;
    is_custom_quote: boolean;
}

interface Props {
    organisation: Organisation | null;
    payments: PaymentRecord[];
    outstandingBalance: number;
    planCalculation: PlanCalculation | null;
    gateways: {
        paystack: boolean;
        flutterwave: boolean;
    };
    bankTransfer: {
        bank_name: string;
        account_name: string;
        account_number: string;
    };
}

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Homepage', href: '/dashboard' },
    { title: 'PAY BILLS', href: '/bills' },
];

const STATUS_BADGE: Record<string, { label: string; classes: string }> = {
    paid: {
        label: 'Paid',
        classes: 'bg-emerald-100 text-emerald-700 dark:bg-emerald-950/60 dark:text-emerald-300',
    },
    pending: {
        label: 'Pending Checkout',
        classes: 'bg-amber-100 text-amber-700 dark:bg-amber-950/60 dark:text-amber-300',
    },
    pending_verification: {
        label: 'Pending Verification',
        classes: 'bg-blue-100 text-blue-700 dark:bg-blue-950/60 dark:text-blue-300',
    },
    unpaid: {
        label: 'Unpaid Invoice',
        classes: 'bg-orange-100 text-orange-700 dark:bg-orange-950/60 dark:text-orange-300',
    },
    failed: {
        label: 'Failed',
        classes: 'bg-rose-100 text-rose-700 dark:bg-rose-950/60 dark:text-rose-300',
    },
    cancelled: {
        label: 'Cancelled',
        classes: 'bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-300',
    },
};

function formatProvider(provider: string): string {
    switch (provider) {
        case 'paystack':
            return 'Paystack';
        case 'flutterwave':
            return 'Flutterwave';
        case 'bank_transfer':
            return 'Bank Transfer';
        case 'pay_later':
            return 'Pay Later Invoice';
        default:
            return provider.replace(/_/g, ' ');
    }
}

function formatDate(iso?: string | null): string {
    if (!iso) return '—';
    return new Date(iso).toLocaleDateString('en-GB', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
    });
}

export default function BillsPage({
    organisation,
    payments,
    outstandingBalance,
    planCalculation,
    gateways,
    bankTransfer,
}: Props) {
    const { auth, flash } = usePage<SharedData>().props;
    const [loadingKey, setLoadingKey] = useState<string | null>(null);
    const [activeTab, setActiveTab] = useState<'online' | 'transfer'>('online');

    const transferForm = useForm({
        payment_id: payments.find(p => !['paid'].includes(p.status))?.id?.toString() ?? '',
        transfer_reference: '',
        sender_name: auth.user?.name ?? '',
    });

    const startGatewayCheckout = (gateway: 'paystack' | 'flutterwave', paymentId?: number) => {
        const key = `${gateway}-${paymentId ?? 'new'}`;
        setLoadingKey(key);

        router.post(
            route('payments.initialize'),
            {
                gateway,
                ...(paymentId ? { payment_id: paymentId } : {}),
            },
            {
                onFinish: () => setLoadingKey(null),
            }
        );
    };

    const approvePayment = (paymentId: number) => {
        setLoadingKey(`approve-${paymentId}`);
        router.post(
            route('admin.payments.approve', paymentId),
            {},
            {
                preserveScroll: true,
                onFinish: () => setLoadingKey(null),
            }
        );
    };

    const submitTransfer = (e: React.FormEvent) => {
        e.preventDefault();
        transferForm.post(route('payments.bank-transfer'), {
            preserveScroll: true,
            onSuccess: () => transferForm.reset('transfer_reference'),
        });
    };

    const orgStatusLabel = organisation?.status?.replace(/_/g, ' ') || 'Active';
    const nextPayableInvoice = payments.find(p => p.is_payable_online);
    const showPaystack = Boolean(gateways.paystack);
    const showFlutterwave = Boolean(gateways.flutterwave) || !gateways.paystack;
    const onlineLabel = showPaystack && showFlutterwave
        ? 'Paystack / Flutterwave'
        : showPaystack
            ? 'Paystack'
            : 'Flutterwave';

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Billing & Payments" />

            <div className="p-4 sm:p-6 md:p-8 max-w-6xl mx-auto w-full space-y-6">
                {/* Page Header */}
                <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold text-gray-900 dark:text-white tracking-tight">
                            Billing &amp; Live Payments
                        </h1>
                        <p className="text-sm text-gray-500 dark:text-gray-400 mt-1">
                            Pay your school subscription online via {onlineLabel}, submit bank transfers, and view receipts.
                        </p>
                    </div>
                </div>

                {/* Flash Banners */}
                {flash?.payment_error && (
                    <div className="flex items-start gap-3 p-4 rounded-xl bg-rose-50 dark:bg-rose-950/50 border border-rose-200 dark:border-rose-800 text-rose-800 dark:text-rose-200 text-sm">
                        <AlertCircle className="w-5 h-5 shrink-0 mt-0.5 text-rose-600 dark:text-rose-400" />
                        <div>
                            <p className="font-bold">Payment Notice</p>
                            <p className="mt-0.5">{flash.payment_error}</p>
                        </div>
                    </div>
                )}

                {flash?.payment_success && (
                    <div className="flex items-start gap-3 p-4 rounded-xl bg-emerald-50 dark:bg-emerald-950/50 border border-emerald-200 dark:border-emerald-800 text-emerald-800 dark:text-emerald-200 text-sm">
                        <CheckCircle2 className="w-5 h-5 shrink-0 mt-0.5 text-emerald-600 dark:text-emerald-400" />
                        <div>
                            <p className="font-bold">Payment Verified &amp; Confirmed</p>
                            <p className="mt-0.5">{flash.status || 'Your subscription payment has been processed successfully.'}</p>
                        </div>
                    </div>
                )}

                {!flash?.payment_success && flash?.status && (
                    <div className="flex items-start gap-3 p-4 rounded-xl bg-blue-50 dark:bg-blue-950/50 border border-blue-200 dark:border-blue-800 text-blue-800 dark:text-blue-200 text-sm">
                        <ShieldCheck className="w-5 h-5 shrink-0 mt-0.5 text-blue-600 dark:text-blue-400" />
                        <p>{flash.status}</p>
                    </div>
                )}

                {/* Top Summary Cards */}
                <div className="grid grid-cols-1 md:grid-cols-3 gap-6">
                    {/* Outstanding Balance */}
                    <div className="bg-[#0B1A30] text-white rounded-xl p-6 shadow-sm border border-[#132B50]">
                        <div className="flex items-center justify-between text-blue-200/80 text-xs font-semibold uppercase tracking-wider">
                            <span>Outstanding Balance</span>
                            <Wallet className="w-5 h-5 text-cyan-400" />
                        </div>
                        <div className="text-3xl font-extrabold text-cyan-400 mt-3">
                            ₦{outstandingBalance.toLocaleString()}
                        </div>
                        <p className="text-xs text-blue-200/75 mt-2">
                            {outstandingBalance > 0
                                ? 'You have an unpaid or pending invoice. Settle online anytime below.'
                                : 'All bills are currently settled. No outstanding dues.'}
                        </p>
                    </div>

                    {/* Active Plan */}
                    <div className="bg-white dark:bg-gray-900 rounded-xl p-6 shadow-xs border border-gray-200 dark:border-gray-800">
                        <div className="flex items-center justify-between text-gray-500 dark:text-gray-400 text-xs font-semibold uppercase tracking-wider">
                            <span>Subscription Plan</span>
                            <CreditCard className="w-5 h-5 text-gray-400" />
                        </div>
                        <div className="text-2xl font-bold text-gray-900 dark:text-white mt-3 capitalize">
                            {organisation?.plan || 'Standard'} Plan
                        </div>
                        <p className="text-xs text-gray-500 dark:text-gray-400 mt-2 capitalize">
                            Billing: {organisation?.billing_cycle || 'Termly'} &bull; Status:{' '}
                            <span className="font-semibold text-gray-800 dark:text-gray-200">{orgStatusLabel}</span>
                        </p>
                    </div>

                    {/* School Profile */}
                    <div className="bg-white dark:bg-gray-900 rounded-xl p-6 shadow-xs border border-gray-200 dark:border-gray-800">
                        <div className="flex items-center justify-between text-gray-500 dark:text-gray-400 text-xs font-semibold uppercase tracking-wider">
                            <span>Institution</span>
                            <Building2 className="w-5 h-5 text-emerald-500" />
                        </div>
                        <div className="text-lg font-bold text-gray-900 dark:text-white mt-3 truncate">
                            {organisation?.school_name || 'Platform Admin View'}
                        </div>
                        <p className="text-xs text-gray-500 dark:text-gray-400 mt-2 capitalize">
                            {organisation
                                ? `${organisation.school_type.replace(/_/g, ' & ')} • ${organisation.student_count || 100} students`
                                : 'Viewing recent organisation payments'}
                        </p>
                    </div>
                </div>

                {/* Live Checkout & Bank Transfer Section (for Schools) */}
                {organisation && (
                    <div className="bg-white dark:bg-gray-900 rounded-xl border border-gray-200 dark:border-gray-800 shadow-xs overflow-hidden">
                        <div className="px-6 py-4 border-b border-gray-100 dark:border-gray-800 flex flex-wrap items-center justify-between gap-3">
                            <div>
                                <h2 className="text-base font-bold text-gray-900 dark:text-white">
                                    {nextPayableInvoice ? 'Settle Outstanding Invoice' : 'Make a Subscription Payment'}
                                </h2>
                                <p className="text-xs text-gray-500 dark:text-gray-400 mt-0.5">
                                    Choose live instant checkout ({onlineLabel}) or submit a direct bank transfer reference.
                                </p>
                            </div>

                            <div className="inline-flex rounded-lg bg-gray-100 dark:bg-gray-800 p-1 text-xs font-semibold">
                                <button
                                    type="button"
                                    onClick={() => setActiveTab('online')}
                                    className={`px-3 py-1.5 rounded-md transition-colors cursor-pointer ${activeTab === 'online'
                                        ? 'bg-white dark:bg-gray-700 text-gray-900 dark:text-white shadow-xs'
                                        : 'text-gray-600 dark:text-gray-400 hover:text-gray-900'
                                        }`}
                                >
                                    {onlineLabel}
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setActiveTab('transfer')}
                                    className={`px-3 py-1.5 rounded-md transition-colors cursor-pointer ${activeTab === 'transfer'
                                        ? 'bg-white dark:bg-gray-700 text-gray-900 dark:text-white shadow-xs'
                                        : 'text-gray-600 dark:text-gray-400 hover:text-gray-900'
                                        }`}
                                >
                                    Direct Bank Transfer
                                </button>
                            </div>
                        </div>

                        {activeTab === 'online' ? (
                            <div className="p-6 space-y-5">
                                {/* Price Breakdown */}
                                <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4 p-4 rounded-xl bg-gray-50 dark:bg-gray-800/60 border border-gray-200 dark:border-gray-700">
                                    <div>
                                        <p className="text-xs font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400">
                                            {nextPayableInvoice ? `Invoice ${nextPayableInvoice.reference}` : `${organisation.plan} Plan (${organisation.billing_cycle})`}
                                        </p>
                                        <p className="text-2xl font-extrabold text-[#0B1A30] dark:text-cyan-400 mt-1">
                                            {nextPayableInvoice
                                                ? `₦${nextPayableInvoice.amount.toLocaleString()}`
                                                : planCalculation && !planCalculation.is_custom_quote
                                                    ? `₦${planCalculation.total.toLocaleString()}`
                                                    : 'Custom Quote'}
                                        </p>
                                        {planCalculation && !planCalculation.is_custom_quote && !nextPayableInvoice && (
                                            <p className="text-xs text-gray-500 dark:text-gray-400 mt-0.5">
                                                {planCalculation.student_count} students × ₦{planCalculation.rate_per_student.toLocaleString()}
                                                {planCalculation.discount > 0 ? ` (includes 10% yearly discount: -₦${planCalculation.discount.toLocaleString()})` : ' / term'}
                                            </p>
                                        )}
                                    </div>

                                    <div className="flex flex-wrap items-center gap-3">
                                        {showPaystack && (
                                            <button
                                                type="button"
                                                disabled={loadingKey !== null || (!nextPayableInvoice && !!planCalculation?.is_custom_quote)}
                                                onClick={() => startGatewayCheckout('paystack', nextPayableInvoice?.id)}
                                                className="inline-flex items-center gap-2 px-5 py-2.5 rounded-xl text-sm font-bold bg-[#00C3F7] hover:bg-[#00aedc] text-[#0B1A30] shadow-xs transition-all disabled:opacity-50 cursor-pointer"
                                            >
                                                {loadingKey === `paystack-${nextPayableInvoice?.id ?? 'new'}` ? (
                                                    <Loader2 className="w-4 h-4 animate-spin" />
                                                ) : (
                                                    <CreditCard className="w-4 h-4" />
                                                )}
                                                Pay with Paystack
                                                <ExternalLink className="w-3.5 h-3.5" />
                                            </button>
                                        )}

                                        {showFlutterwave && (
                                            <button
                                                type="button"
                                                disabled={loadingKey !== null || (!nextPayableInvoice && !!planCalculation?.is_custom_quote)}
                                                onClick={() => startGatewayCheckout('flutterwave', nextPayableInvoice?.id)}
                                                className="inline-flex items-center gap-2 px-5 py-2.5 rounded-xl text-sm font-bold text-white bg-[#0B1A30] hover:bg-[#142B54] shadow-xs transition-all disabled:opacity-50 cursor-pointer"
                                            >
                                                {loadingKey === `flutterwave-${nextPayableInvoice?.id ?? 'new'}` ? (
                                                    <Loader2 className="w-4 h-4 animate-spin" />
                                                ) : (
                                                    <CreditCard className="w-4 h-4 text-amber-400" />
                                                )}
                                                Pay with Flutterwave
                                                <ExternalLink className="w-3.5 h-3.5" />
                                            </button>
                                        )}
                                    </div>
                                </div>

                                {/* Gateway Status Pills */}
                                <div className="flex flex-wrap items-center gap-4 text-xs text-gray-500 dark:text-gray-400">
                                    {showPaystack && (
                                        <span className="inline-flex items-center gap-1.5">
                                            <span className="w-2 h-2 rounded-full bg-emerald-500" />
                                            Paystack: Live Ready
                                        </span>
                                    )}
                                    {showFlutterwave && (
                                        <span className="inline-flex items-center gap-1.5">
                                            <span className={`w-2 h-2 rounded-full ${gateways.flutterwave ? 'bg-emerald-500' : 'bg-amber-400'}`} />
                                            Flutterwave: {gateways.flutterwave ? 'Live Ready' : 'Set FLW_SECRET_KEY in .env'}
                                        </span>
                                    )}
                                </div>
                            </div>
                        ) : (
                            <form onSubmit={submitTransfer} className="p-6 space-y-5">
                                <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                                    <div className="p-4 rounded-xl bg-blue-50/70 dark:bg-blue-950/30 border border-blue-200 dark:border-blue-900 space-y-2 text-sm">
                                        <p className="font-bold text-gray-900 dark:text-white">Official Bank Account Details</p>
                                        <div className="flex justify-between">
                                            <span className="text-gray-500 dark:text-gray-400">Bank Name</span>
                                            <span className="font-semibold text-gray-900 dark:text-white">{bankTransfer.bank_name}</span>
                                        </div>
                                        <div className="flex justify-between">
                                            <span className="text-gray-500 dark:text-gray-400">Account Name</span>
                                            <span className="font-semibold text-gray-900 dark:text-white">{bankTransfer.account_name}</span>
                                        </div>
                                        <div className="flex justify-between">
                                            <span className="text-gray-500 dark:text-gray-400">Account Number</span>
                                            <span className="font-mono font-bold text-[#0B1A30] dark:text-cyan-400">{bankTransfer.account_number}</span>
                                        </div>
                                        <p className="text-xs text-gray-500 dark:text-gray-400 pt-2 border-t border-blue-200/70 dark:border-blue-900">
                                            Use your school name (<strong>{organisation.school_name}</strong>) as narration, then submit your transfer reference on the right.
                                        </p>
                                    </div>

                                    <div className="space-y-3.5">
                                        <div>
                                            <label className="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-1">
                                                Transfer / Teller Reference <span className="text-rose-500">*</span>
                                            </label>
                                            <input
                                                type="text"
                                                required
                                                value={transferForm.data.transfer_reference}
                                                onChange={e => transferForm.setData('transfer_reference', e.target.value)}
                                                placeholder="e.g. NIP/20261204/009482"
                                                className="w-full px-3.5 py-2.5 border border-gray-300 dark:border-gray-700 rounded-xl text-sm bg-white dark:bg-gray-800 text-gray-900 dark:text-white"
                                            />
                                            {transferForm.errors.transfer_reference && (
                                                <p className="text-xs text-rose-500 mt-1">{transferForm.errors.transfer_reference}</p>
                                            )}
                                        </div>

                                        <div>
                                            <label className="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-1">
                                                Sender Account Name
                                            </label>
                                            <input
                                                type="text"
                                                value={transferForm.data.sender_name}
                                                onChange={e => transferForm.setData('sender_name', e.target.value)}
                                                placeholder="Account holder name"
                                                className="w-full px-3.5 py-2.5 border border-gray-300 dark:border-gray-700 rounded-xl text-sm bg-white dark:bg-gray-800 text-gray-900 dark:text-white"
                                            />
                                        </div>

                                        <button
                                            type="submit"
                                            disabled={transferForm.processing}
                                            className="inline-flex items-center gap-2 px-5 py-2.5 rounded-xl text-sm font-bold text-white bg-[#0B1A30] hover:bg-[#142B54] transition-colors disabled:opacity-50 cursor-pointer"
                                        >
                                            {transferForm.processing ? <Loader2 className="w-4 h-4 animate-spin" /> : <Clock className="w-4 h-4" />}
                                            Submit Transfer for Verification
                                        </button>
                                    </div>
                                </div>
                            </form>
                        )}
                    </div>
                )}

                {/* Invoices & Receipts Table */}
                <div className="bg-white dark:bg-gray-900 rounded-xl border border-gray-200 dark:border-gray-800 shadow-xs overflow-hidden">
                    <div className="px-6 py-4 border-b border-gray-100 dark:border-gray-800 flex items-center justify-between">
                        <h2 className="text-sm font-bold text-gray-900 dark:text-white">
                            Payment Invoices &amp; Receipts
                        </h2>
                        <span className={`text-xs px-2.5 py-1 rounded-full font-semibold ${outstandingBalance > 0
                            ? 'text-amber-700 bg-amber-50 dark:bg-amber-950/60 dark:text-amber-300'
                            : 'text-emerald-700 bg-emerald-50 dark:bg-emerald-950/60 dark:text-emerald-300'
                            }`}>
                            {outstandingBalance > 0 ? `₦${outstandingBalance.toLocaleString()} Due` : 'Account Up to Date'}
                        </span>
                    </div>

                    {payments.length === 0 ? (
                        <div className="p-10 text-center text-gray-400 text-sm">
                            <Receipt className="w-10 h-10 mx-auto text-gray-300 dark:text-gray-600 mb-2" />
                            No invoices or payment receipts recorded yet.
                        </div>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-left text-sm">
                                <thead className="bg-gray-50 dark:bg-gray-800/60 text-xs uppercase text-gray-500 dark:text-gray-400 border-b border-gray-100 dark:border-gray-800">
                                    <tr>
                                        <th className="px-6 py-3 font-semibold">Reference</th>
                                        <th className="px-6 py-3 font-semibold">Details</th>
                                        <th className="px-6 py-3 font-semibold">Method</th>
                                        <th className="px-6 py-3 font-semibold">Amount</th>
                                        <th className="px-6 py-3 font-semibold">Status</th>
                                        <th className="px-6 py-3 font-semibold">Date</th>
                                        <th className="px-6 py-3 font-semibold text-right">Actions</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-gray-100 dark:divide-gray-800">
                                    {payments.map(payment => {
                                        const badge = STATUS_BADGE[payment.status] ?? {
                                            label: payment.status,
                                            classes: 'bg-gray-100 text-gray-700',
                                        };

                                        return (
                                            <tr key={payment.id} className="hover:bg-gray-50/50 dark:hover:bg-gray-800/30 transition-colors">
                                                <td className="px-6 py-4">
                                                    <div className="font-mono text-xs font-bold text-gray-900 dark:text-white">
                                                        {payment.reference}
                                                    </div>
                                                    {payment.provider_reference && (
                                                        <div className="font-mono text-[11px] text-gray-500 mt-0.5">
                                                            Ref: {payment.provider_reference}
                                                        </div>
                                                    )}
                                                </td>
                                                <td className="px-6 py-4">
                                                    <div className="font-medium text-gray-900 dark:text-white">
                                                        {payment.description || `${payment.plan} (${payment.billing_cycle})`}
                                                    </div>
                                                    {!organisation && payment.school_name && (
                                                        <div className="text-xs text-gray-500">{payment.school_name}</div>
                                                    )}
                                                    {payment.due_at && payment.status !== 'paid' && (
                                                        <div className="text-[11px] text-amber-600 dark:text-amber-400 mt-0.5">
                                                            Due {formatDate(payment.due_at)}
                                                        </div>
                                                    )}
                                                </td>
                                                <td className="px-6 py-4 text-xs text-gray-600 dark:text-gray-300">
                                                    {formatProvider(payment.provider)}
                                                    {payment.channel && (
                                                        <div className="text-[11px] text-gray-400 capitalize">{payment.channel}</div>
                                                    )}
                                                </td>
                                                <td className="px-6 py-4 font-bold text-gray-900 dark:text-white whitespace-nowrap">
                                                    {payment.amount > 0 ? `₦${payment.amount.toLocaleString()}` : 'Custom'}
                                                </td>
                                                <td className="px-6 py-4 whitespace-nowrap">
                                                    <span className={`inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold ${badge.classes}`}>
                                                        {badge.label}
                                                    </span>
                                                </td>
                                                <td className="px-6 py-4 text-xs text-gray-500 dark:text-gray-400 whitespace-nowrap">
                                                    {formatDate(payment.paid_at || payment.created_at)}
                                                </td>
                                                <td className="px-6 py-4 text-right whitespace-nowrap">
                                                    <div className="inline-flex items-center gap-2">
                                                        {organisation && payment.is_payable_online && (
                                                            <>
                                                                {showPaystack && (
                                                                    <button
                                                                        type="button"
                                                                        disabled={loadingKey !== null}
                                                                        onClick={() => startGatewayCheckout('paystack', payment.id)}
                                                                        className="px-2.5 py-1.5 rounded-lg text-xs font-bold bg-[#00C3F7]/15 text-[#0B1A30] dark:text-cyan-300 hover:bg-[#00C3F7]/25 transition-colors cursor-pointer disabled:opacity-50"
                                                                    >
                                                                        Paystack
                                                                    </button>
                                                                )}
                                                                {showFlutterwave && (
                                                                    <button
                                                                        type="button"
                                                                        disabled={loadingKey !== null}
                                                                        onClick={() => startGatewayCheckout('flutterwave', payment.id)}
                                                                        className="px-2.5 py-1.5 rounded-lg text-xs font-bold bg-[#0B1A30] text-white hover:bg-[#142B54] transition-colors cursor-pointer disabled:opacity-50"
                                                                    >
                                                                        Pay with Flutterwave
                                                                    </button>
                                                                )}
                                                            </>
                                                        )}
                                                        {auth.user?.is_admin && payment.status !== 'paid' && (
                                                            <button
                                                                type="button"
                                                                disabled={loadingKey !== null}
                                                                onClick={() => approvePayment(payment.id)}
                                                                className="px-2.5 py-1.5 rounded-lg text-xs font-bold bg-emerald-600 text-white hover:bg-emerald-700 transition-colors cursor-pointer disabled:opacity-50"
                                                            >
                                                                Approve
                                                            </button>
                                                        )}
                                                        {payment.status === 'paid' && (
                                                            <span className="inline-flex items-center gap-1 text-xs font-semibold text-emerald-600 dark:text-emerald-400">
                                                                <CheckCircle2 className="w-4 h-4" /> Settled
                                                            </span>
                                                        )}
                                                    </div>
                                                </td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>
                    )}
                </div>
            </div>
        </AppLayout>
    );
}

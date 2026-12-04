import AdminLayout from '@/layouts/admin-layout';
import { type SharedData } from '@/types';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import {
    Building2,
    CheckCircle2,
    Clock,
    CreditCard,
    ExternalLink,
    Globe,
    Mail,
    MapPin,
    Phone,
    Search,
    Settings2,
    Users,
    Wallet,
    X,
} from 'lucide-react';
import { useState } from 'react';

interface PaymentRecord {
    id: number;
    reference: string;
    provider: string;
    provider_reference: string | null;
    amount: number;
    status: string;
    channel: string | null;
    description: string | null;
    due_at: string | null;
    paid_at: string | null;
    created_at: string;
}

interface EnrolledSchool {
    id: number;
    school_name: string;
    subdomain: string | null;
    custom_domain: string | null;
    portal_url: string;
    school_type: string;
    plan: 'standard' | 'premium' | 'enterprise';
    billing_cycle: 'termly' | 'yearly';
    payment_method: string | null;
    address: string | null;
    city: string | null;
    state: string | null;
    phone: string | null;
    website: string | null;
    student_count: number | null;
    status: 'active' | 'pending_payment' | 'pending_verification' | 'suspended';
    created_at: string;
    total_paid: number;
    outstanding_balance: number;
    owner: { id: number; name: string; email: string } | null;
    payments: PaymentRecord[];
}

interface PaginatedSchools {
    data: EnrolledSchool[];
    current_page: number;
    last_page: number;
    from: number;
    to: number;
    total: number;
    links: { url: string | null; label: string; active: boolean }[];
}

interface Summary {
    total_schools: number;
    active_schools: number;
    pending_schools: number;
    total_revenue: number;
}

interface Props {
    schools: PaginatedSchools;
    summary: Summary;
    search: string;
    status: string;
    plan: string;
}

const STATUS_CONFIG: Record<string, { label: string; cls: string }> = {
    active:               { label: 'Active',               cls: 'bg-emerald-100 text-emerald-700' },
    pending_payment:      { label: 'Pending Payment',      cls: 'bg-amber-100 text-amber-700' },
    pending_verification: { label: 'Pending Verification', cls: 'bg-blue-100 text-blue-700' },
    suspended:            { label: 'Suspended',            cls: 'bg-rose-100 text-rose-700' },
};

const PAYMENT_STATUS_BADGE: Record<string, { label: string; cls: string }> = {
    paid:                 { label: 'Paid',      cls: 'bg-emerald-100 text-emerald-700' },
    pending:              { label: 'Pending',   cls: 'bg-amber-100 text-amber-700' },
    pending_verification: { label: 'Verifying', cls: 'bg-blue-100 text-blue-700' },
    unpaid:               { label: 'Unpaid',    cls: 'bg-orange-100 text-orange-700' },
    failed:               { label: 'Failed',    cls: 'bg-rose-100 text-rose-700' },
    cancelled:            { label: 'Cancelled', cls: 'bg-gray-100 text-gray-600' },
};

function formatDate(iso?: string | null): string {
    if (!iso) return '—';
    return new Date(iso).toLocaleDateString('en-GB', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
    });
}

function SchoolManageModal({
    school,
    onClose,
}: {
    school: EnrolledSchool;
    onClose: () => void;
}) {
    const [approvingId, setApprovingId] = useState<number | null>(null);

    const { data, setData, patch, processing, errors } = useForm({
        school_name:   school.school_name,
        subdomain:     school.subdomain ?? '',
        custom_domain: school.custom_domain ?? '',
        plan:          school.plan,
        billing_cycle: school.billing_cycle,
        student_count: school.student_count?.toString() ?? '',
        status:        school.status,
    });

    const handleSave = (e: React.FormEvent) => {
        e.preventDefault();
        patch(`/admin/schools/${school.id}`, {
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    };

    const approvePayment = (paymentId: number) => {
        setApprovingId(paymentId);
        router.post(
            `/admin/payments/${paymentId}/approve`,
            {},
            {
                preserveScroll: true,
                onFinish: () => {
                    setApprovingId(null);
                    onClose();
                },
            }
        );
    };

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4 overflow-y-auto">
            <div className="bg-white rounded-2xl shadow-2xl border border-gray-200 w-full max-w-3xl max-h-[90vh] overflow-y-auto">
                {/* Modal Header */}
                <div className="px-6 py-4 border-b border-gray-100 flex items-center justify-between sticky top-0 bg-white z-10">
                    <div>
                        <h2 className="text-lg font-bold text-gray-900">{school.school_name}</h2>
                        <p className="text-xs text-gray-500 mt-0.5">
                            Enrolled on {formatDate(school.created_at)} &bull; Ref: KRY-ORG-{school.id.toString().padStart(4, '0')}
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        className="p-2 rounded-lg text-gray-400 hover:text-gray-700 hover:bg-gray-100 transition-colors cursor-pointer"
                    >
                        <X className="w-5 h-5" />
                    </button>
                </div>

                <div className="p-6 space-y-6">
                    {/* School Contact Info */}
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 p-4 rounded-xl bg-gray-50 border border-gray-100 text-xs">
                        <div className="space-y-1.5">
                            <p className="font-bold text-gray-700 uppercase tracking-wider text-[10px]">Administrator / Contact</p>
                            <p className="font-semibold text-gray-900 text-sm">{school.owner?.name ?? '—'}</p>
                            <p className="text-gray-600 flex items-center gap-1.5">
                                <Mail className="w-3.5 h-3.5 text-gray-400" />
                                {school.owner?.email ?? '—'}
                            </p>
                            {school.phone && (
                                <p className="text-gray-600 flex items-center gap-1.5">
                                    <Phone className="w-3.5 h-3.5 text-gray-400" />
                                    {school.phone}
                                </p>
                            )}
                        </div>
                        <div className="space-y-1.5">
                            <p className="font-bold text-gray-700 uppercase tracking-wider text-[10px]">Location &amp; Portal</p>
                            <p className="text-gray-700 capitalize font-medium">
                                {school.school_type.replace(/_/g, ' & ')}
                            </p>
                            <p className="text-gray-600 flex items-start gap-1.5">
                                <MapPin className="w-3.5 h-3.5 text-gray-400 shrink-0 mt-0.5" />
                                {[school.address, school.city, school.state].filter(Boolean).join(', ') || 'No address provided'}
                            </p>
                            <a
                                href={school.portal_url}
                                target="_blank"
                                rel="noreferrer"
                                className="inline-flex items-center gap-1 text-[#2563EB] font-semibold hover:underline"
                            >
                                <Globe className="w-3.5 h-3.5" />
                                {school.portal_url}
                                <ExternalLink className="w-3 h-3" />
                            </a>
                        </div>
                    </div>

                    {/* Edit School Setup Form */}
                    <form onSubmit={handleSave} className="space-y-4">
                        <h3 className="text-sm font-bold text-gray-900">Work on Enrollment Details</h3>

                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div className="sm:col-span-2">
                                <label className="block text-xs font-semibold text-gray-700 mb-1">School Name</label>
                                <input
                                    type="text"
                                    value={data.school_name}
                                    onChange={e => setData('school_name', e.target.value)}
                                    className="w-full px-3.5 py-2 text-sm border border-gray-200 rounded-xl focus:outline-none focus:ring-2 focus:ring-[#6B1F2B]/30 focus:border-[#6B1F2B]"
                                />
                                {errors.school_name && <p className="text-xs text-rose-600 mt-1">{errors.school_name}</p>}
                            </div>

                            <div>
                                <label className="block text-xs font-semibold text-gray-700 mb-1">
                                    Krystal Subdomain (.krystalschool.com.ng)
                                </label>
                                <input
                                    type="text"
                                    value={data.subdomain}
                                    onChange={e => setData('subdomain', e.target.value.toLowerCase().replace(/[^a-z0-9-]/g, ''))}
                                    className="w-full px-3.5 py-2 text-sm border border-gray-200 rounded-xl focus:outline-none focus:ring-2 focus:ring-[#6B1F2B]/30 focus:border-[#6B1F2B]"
                                />
                                {errors.subdomain && <p className="text-xs text-rose-600 mt-1">{errors.subdomain}</p>}
                            </div>

                            <div>
                                <label className="block text-xs font-semibold text-gray-700 mb-1">
                                    Custom Domain (optional)
                                </label>
                                <input
                                    type="text"
                                    value={data.custom_domain}
                                    onChange={e => setData('custom_domain', e.target.value)}
                                    placeholder="e.g. portal.school.edu.ng"
                                    className="w-full px-3.5 py-2 text-sm border border-gray-200 rounded-xl focus:outline-none focus:ring-2 focus:ring-[#6B1F2B]/30 focus:border-[#6B1F2B]"
                                />
                                {errors.custom_domain && <p className="text-xs text-rose-600 mt-1">{errors.custom_domain}</p>}
                            </div>

                            <div>
                                <label className="block text-xs font-semibold text-gray-700 mb-1">Plan</label>
                                <select
                                    value={data.plan}
                                    onChange={e => setData('plan', e.target.value as EnrolledSchool['plan'])}
                                    className="w-full px-3.5 py-2 text-sm border border-gray-200 rounded-xl bg-white focus:outline-none focus:ring-2 focus:ring-[#6B1F2B]/30 focus:border-[#6B1F2B]"
                                >
                                    <option value="standard">Standard (₦500/student/term)</option>
                                    <option value="premium">Premium (₦1,000/student/term)</option>
                                    <option value="enterprise">Enterprise (Custom)</option>
                                </select>
                            </div>

                            <div>
                                <label className="block text-xs font-semibold text-gray-700 mb-1">Billing Cycle</label>
                                <select
                                    value={data.billing_cycle}
                                    onChange={e => setData('billing_cycle', e.target.value as EnrolledSchool['billing_cycle'])}
                                    className="w-full px-3.5 py-2 text-sm border border-gray-200 rounded-xl bg-white focus:outline-none focus:ring-2 focus:ring-[#6B1F2B]/30 focus:border-[#6B1F2B]"
                                >
                                    <option value="termly">Termly</option>
                                    <option value="yearly">Yearly</option>
                                </select>
                            </div>

                            <div>
                                <label className="block text-xs font-semibold text-gray-700 mb-1">Student Count</label>
                                <input
                                    type="number"
                                    min={1}
                                    value={data.student_count}
                                    onChange={e => setData('student_count', e.target.value)}
                                    className="w-full px-3.5 py-2 text-sm border border-gray-200 rounded-xl focus:outline-none focus:ring-2 focus:ring-[#6B1F2B]/30 focus:border-[#6B1F2B]"
                                />
                            </div>

                            <div>
                                <label className="block text-xs font-semibold text-gray-700 mb-1">Enrollment Status</label>
                                <select
                                    value={data.status}
                                    onChange={e => setData('status', e.target.value as EnrolledSchool['status'])}
                                    className="w-full px-3.5 py-2 text-sm border border-gray-200 rounded-xl bg-white focus:outline-none focus:ring-2 focus:ring-[#6B1F2B]/30 focus:border-[#6B1F2B]"
                                >
                                    <option value="active">Active</option>
                                    <option value="pending_payment">Pending Payment</option>
                                    <option value="pending_verification">Pending Verification</option>
                                    <option value="suspended">Suspended</option>
                                </select>
                            </div>
                        </div>

                        <div className="flex items-center justify-end gap-3 pt-2">
                            <button
                                type="button"
                                onClick={onClose}
                                className="px-4 py-2 text-sm font-medium text-gray-600 hover:text-gray-900 rounded-xl border border-gray-200 hover:bg-gray-50 cursor-pointer"
                            >
                                Cancel
                            </button>
                            <button
                                type="submit"
                                disabled={processing}
                                className="px-5 py-2 text-sm font-semibold text-white bg-[#6B1F2B] hover:bg-[#541828] rounded-xl transition-colors disabled:opacity-50 cursor-pointer"
                            >
                                {processing ? 'Saving…' : 'Save Changes'}
                            </button>
                        </div>
                    </form>

                    {/* School Invoices & Payments */}
                    <div className="border-t border-gray-100 pt-5 space-y-3">
                        <div className="flex items-center justify-between">
                            <h3 className="text-sm font-bold text-gray-900">Invoices &amp; Payments</h3>
                            <div className="text-xs text-gray-500">
                                Paid: <strong className="text-emerald-600">₦{school.total_paid.toLocaleString()}</strong>
                                {' · '}
                                Due: <strong className="text-amber-600">₦{school.outstanding_balance.toLocaleString()}</strong>
                            </div>
                        </div>

                        {school.payments.length === 0 ? (
                            <p className="text-xs text-gray-400 py-4 text-center bg-gray-50 rounded-xl">
                                No payment records yet for this school.
                            </p>
                        ) : (
                            <div className="divide-y divide-gray-100 border border-gray-100 rounded-xl overflow-hidden">
                                {school.payments.map(p => {
                                    const badge = PAYMENT_STATUS_BADGE[p.status] ?? { label: p.status, cls: 'bg-gray-100 text-gray-600' };
                                    return (
                                        <div key={p.id} className="px-4 py-3 flex flex-wrap items-center justify-between gap-3 bg-white text-xs">
                                            <div>
                                                <p className="font-mono font-bold text-gray-900">{p.reference}</p>
                                                <p className="text-gray-500 mt-0.5">
                                                    {p.provider.replace(/_/g, ' ')} &bull; {p.description || 'Subscription'}
                                                    {p.provider_reference ? ` · Ref: ${p.provider_reference}` : ''}
                                                </p>
                                            </div>
                                            <div className="flex items-center gap-3">
                                                <span className="font-bold text-gray-900 text-sm">
                                                    ₦{p.amount.toLocaleString()}
                                                </span>
                                                <span className={`px-2 py-0.5 rounded-full font-semibold ${badge.cls}`}>
                                                    {badge.label}
                                                </span>
                                                {p.status !== 'paid' && (
                                                    <button
                                                        type="button"
                                                        disabled={approvingId === p.id}
                                                        onClick={() => approvePayment(p.id)}
                                                        className="px-3 py-1 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white font-semibold transition-colors disabled:opacity-50 cursor-pointer"
                                                    >
                                                        {approvingId === p.id ? 'Approving…' : 'Approve & Activate'}
                                                    </button>
                                                )}
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>
                        )}
                    </div>
                </div>
            </div>
        </div>
    );
}

export default function AdminSchools({ schools, summary, search, status, plan }: Props) {
    const { flash } = usePage<SharedData>().props;
    const { data, setData, get } = useForm({ search, status, plan });
    const [selectedSchool, setSelectedSchool] = useState<EnrolledSchool | null>(null);

    const handleFilter = (e: React.FormEvent) => {
        e.preventDefault();
        get('/admin/schools', { preserveState: true, replace: true });
    };

    const updateStatus = (school: EnrolledSchool, newStatus: string) => {
        router.patch(`/admin/schools/${school.id}/status`, { status: newStatus }, { preserveScroll: true });
    };

    return (
        <AdminLayout title="Enrolled Schools" breadcrumbs={[{ title: 'Enrolled Schools', href: '/admin/schools' }]}>
            <Head title="Admin – Enrolled Schools" />

            <div className="max-w-7xl mx-auto space-y-6">
                {/* Header */}
                <div>
                    <h1 className="text-2xl font-bold text-gray-900">Enrolled Schools</h1>
                    <p className="text-sm text-gray-500 mt-0.5">
                        View all enrolled schools, manage their domain &amp; subscription status, and verify payments.
                    </p>
                </div>

                {/* Flash Notice */}
                {flash?.status && (
                    <div className="flex items-center gap-2.5 p-4 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-800 text-sm">
                        <CheckCircle2 className="w-4 h-4 text-emerald-600 shrink-0" />
                        <span>{flash.status}</span>
                    </div>
                )}

                {/* Summary Cards */}
                <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                    <div className="bg-white rounded-2xl border border-gray-100 p-5 flex items-start gap-3.5">
                        <div className="w-10 h-10 rounded-xl bg-[#6B1F2B]/10 flex items-center justify-center shrink-0">
                            <Building2 className="w-5 h-5 text-[#6B1F2B]" />
                        </div>
                        <div>
                            <p className="text-2xl font-bold text-gray-900">{summary.total_schools}</p>
                            <p className="text-xs font-medium text-gray-500 mt-0.5">Total Enrolled</p>
                        </div>
                    </div>

                    <div className="bg-white rounded-2xl border border-gray-100 p-5 flex items-start gap-3.5">
                        <div className="w-10 h-10 rounded-xl bg-emerald-100 flex items-center justify-center shrink-0">
                            <CheckCircle2 className="w-5 h-5 text-emerald-600" />
                        </div>
                        <div>
                            <p className="text-2xl font-bold text-gray-900">{summary.active_schools}</p>
                            <p className="text-xs font-medium text-gray-500 mt-0.5">Active Schools</p>
                        </div>
                    </div>

                    <div className="bg-white rounded-2xl border border-gray-100 p-5 flex items-start gap-3.5">
                        <div className="w-10 h-10 rounded-xl bg-amber-100 flex items-center justify-center shrink-0">
                            <Clock className="w-5 h-5 text-amber-600" />
                        </div>
                        <div>
                            <p className="text-2xl font-bold text-gray-900">{summary.pending_schools}</p>
                            <p className="text-xs font-medium text-gray-500 mt-0.5">Pending Action</p>
                        </div>
                    </div>

                    <div className="bg-[#6B1F2B] rounded-2xl p-5 flex items-start gap-3.5 text-white">
                        <div className="w-10 h-10 rounded-xl bg-white/15 flex items-center justify-center shrink-0">
                            <Wallet className="w-5 h-5 text-white" />
                        </div>
                        <div>
                            <p className="text-2xl font-bold">₦{summary.total_revenue.toLocaleString()}</p>
                            <p className="text-xs font-medium text-white/75 mt-0.5">Verified Revenue</p>
                        </div>
                    </div>
                </div>

                {/* Filters */}
                <form onSubmit={handleFilter} className="flex flex-wrap gap-3">
                    <div className="relative flex-1 min-w-[220px] max-w-sm">
                        <Search className="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-gray-400" />
                        <input
                            type="text"
                            value={data.search}
                            onChange={e => setData('search', e.target.value)}
                            placeholder="Search school, domain, owner, email…"
                            className="w-full pl-9 pr-4 py-2.5 text-sm border border-gray-200 rounded-xl bg-white focus:outline-none focus:ring-2 focus:ring-[#6B1F2B]/30 focus:border-[#6B1F2B]"
                        />
                    </div>
                    <select
                        value={data.status}
                        onChange={e => setData('status', e.target.value)}
                        className="px-4 py-2.5 text-sm border border-gray-200 rounded-xl bg-white focus:outline-none focus:ring-2 focus:ring-[#6B1F2B]/30 focus:border-[#6B1F2B]"
                    >
                        <option value="">All Statuses</option>
                        <option value="active">Active</option>
                        <option value="pending_payment">Pending Payment</option>
                        <option value="pending_verification">Pending Verification</option>
                        <option value="suspended">Suspended</option>
                    </select>
                    <select
                        value={data.plan}
                        onChange={e => setData('plan', e.target.value)}
                        className="px-4 py-2.5 text-sm border border-gray-200 rounded-xl bg-white focus:outline-none focus:ring-2 focus:ring-[#6B1F2B]/30 focus:border-[#6B1F2B]"
                    >
                        <option value="">All Plans</option>
                        <option value="standard">Standard</option>
                        <option value="premium">Premium</option>
                        <option value="enterprise">Enterprise</option>
                    </select>
                    <button
                        type="submit"
                        className="px-5 py-2.5 bg-[#6B1F2B] text-white text-sm font-medium rounded-xl hover:bg-[#541828] transition-colors cursor-pointer"
                    >
                        Filter
                    </button>
                </form>

                {/* Enrolled Schools Table */}
                <div className="bg-white rounded-2xl border border-gray-100 overflow-hidden">
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="bg-gray-50 border-b border-gray-100">
                                    <th className="text-left px-5 py-3.5 font-semibold text-gray-600">School &amp; Owner</th>
                                    <th className="text-left px-5 py-3.5 font-semibold text-gray-600">Portal Domain</th>
                                    <th className="text-left px-5 py-3.5 font-semibold text-gray-600">Plan &amp; Size</th>
                                    <th className="text-left px-5 py-3.5 font-semibold text-gray-600">Payments</th>
                                    <th className="text-left px-5 py-3.5 font-semibold text-gray-600">Status</th>
                                    <th className="text-right px-5 py-3.5 font-semibold text-gray-600">Actions</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-50">
                                {schools.data.length === 0 && (
                                    <tr>
                                        <td colSpan={6} className="text-center py-12 text-gray-400">
                                            No enrolled schools found.
                                        </td>
                                    </tr>
                                )}
                                {schools.data.map(school => {
                                    const sc = STATUS_CONFIG[school.status] ?? { label: school.status, cls: 'bg-gray-100 text-gray-600' };
                                    return (
                                        <tr key={school.id} className="hover:bg-gray-50/70 transition-colors">
                                            <td className="px-5 py-4">
                                                <p className="font-bold text-gray-900">{school.school_name}</p>
                                                <p className="text-xs text-gray-500 capitalize">
                                                    {school.school_type.replace(/_/g, ' & ')}
                                                </p>
                                                {school.owner && (
                                                    <p className="text-xs text-gray-500 mt-1">
                                                        {school.owner.name} &bull; {school.owner.email}
                                                    </p>
                                                )}
                                                {school.phone && (
                                                    <p className="text-[11px] text-gray-400">{school.phone}</p>
                                                )}
                                            </td>

                                            <td className="px-5 py-4">
                                                <a
                                                    href={school.portal_url}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    className="inline-flex items-center gap-1 text-xs font-semibold text-[#2563EB] hover:underline break-all"
                                                >
                                                    {school.portal_url.replace('https://', '')}
                                                    <ExternalLink className="w-3 h-3 shrink-0" />
                                                </a>
                                                {school.custom_domain && (
                                                    <span className="block mt-1 inline-flex text-[10px] font-bold px-2 py-0.5 rounded-full bg-blue-50 text-blue-700 w-fit">
                                                        Custom Domain
                                                    </span>
                                                )}
                                            </td>

                                            <td className="px-5 py-4 whitespace-nowrap">
                                                <p className="font-semibold text-gray-900 capitalize">
                                                    {school.plan} <span className="text-gray-400 font-normal">({school.billing_cycle})</span>
                                                </p>
                                                <p className="text-xs text-gray-500 flex items-center gap-1 mt-0.5">
                                                    <Users className="w-3.5 h-3.5 text-gray-400" />
                                                    {school.student_count ?? 100} students
                                                </p>
                                            </td>

                                            <td className="px-5 py-4 whitespace-nowrap">
                                                <p className="text-xs text-gray-700 flex items-center gap-1">
                                                    <CreditCard className="w-3.5 h-3.5 text-gray-400" />
                                                    <span className="capitalize">{(school.payment_method || '—').replace(/_/g, ' ')}</span>
                                                </p>
                                                <p className="text-xs mt-0.5">
                                                    <span className="text-emerald-600 font-semibold">Paid: ₦{school.total_paid.toLocaleString()}</span>
                                                </p>
                                                {school.outstanding_balance > 0 && (
                                                    <p className="text-[11px] text-amber-600 font-semibold">
                                                        Due: ₦{school.outstanding_balance.toLocaleString()}
                                                    </p>
                                                )}
                                            </td>

                                            <td className="px-5 py-4 whitespace-nowrap">
                                                <select
                                                    value={school.status}
                                                    onChange={e => updateStatus(school, e.target.value)}
                                                    className={`text-xs font-semibold px-2.5 py-1.5 rounded-full border-0 cursor-pointer focus:outline-none focus:ring-2 focus:ring-[#6B1F2B]/30 ${sc.cls}`}
                                                >
                                                    <option value="active">Active</option>
                                                    <option value="pending_payment">Pending Payment</option>
                                                    <option value="pending_verification">Pending Verification</option>
                                                    <option value="suspended">Suspended</option>
                                                </select>
                                                <p className="text-[11px] text-gray-400 mt-1">{formatDate(school.created_at)}</p>
                                            </td>

                                            <td className="px-5 py-4 text-right whitespace-nowrap">
                                                <button
                                                    type="button"
                                                    onClick={() => setSelectedSchool(school)}
                                                    className="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl text-xs font-semibold bg-[#6B1F2B] hover:bg-[#541828] text-white transition-colors cursor-pointer"
                                                >
                                                    <Settings2 className="w-3.5 h-3.5" />
                                                    Manage
                                                </button>
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>

                    {/* Pagination */}
                    {schools.last_page > 1 && (
                        <div className="px-5 py-3.5 border-t border-gray-100 flex items-center justify-between text-xs text-gray-500">
                            <span>
                                Showing {schools.from}–{schools.to} of {schools.total}
                            </span>
                            <div className="flex gap-1">
                                {schools.links.map((link, idx) => (
                                    <Link
                                        key={idx}
                                        href={link.url || '#'}
                                        preserveScroll
                                        className={`px-3 py-1.5 rounded-lg font-medium ${
                                            link.active
                                                ? 'bg-[#6B1F2B] text-white'
                                                : link.url
                                                    ? 'hover:bg-gray-100 text-gray-700'
                                                    : 'text-gray-300 pointer-events-none'
                                        }`}
                                        dangerouslySetInnerHTML={{ __html: link.label }}
                                    />
                                ))}
                            </div>
                        </div>
                    )}
                </div>
            </div>

            {selectedSchool && (
                <SchoolManageModal
                    school={selectedSchool}
                    onClose={() => setSelectedSchool(null)}
                />
            )}
        </AdminLayout>
    );
}

export type Terms = {
    name: string; billing_mode: 'prepaid' | 'postpaid'; access_type: 'pppoe' | 'ipoe' | 'static';
    monthly_price_idr: number; download_kbps: number; upload_kbps: number; installation_fee_idr: number;
    installation_timing: 'free' | 'before_install' | 'after_install'; available: boolean;
    resume_mode?: 'fixed_prorata' | 'fixed_free' | 'rolling' | null;
    postpaid_issuance?: 'earned' | 'lead' | null;
    upgrade_mode?: 'pay_first' | 'next_bill' | 'next_period';
};
export type Revision = Terms & { product_id: string; revision: number };
export type Product = Revision & { id: string; code: string };
export type Page<T> = { data: T[]; current_page: number; last_page: number; total: number };
export const rupiah = (value: number) => new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }).format(value);
export const timingLabel = (value: Terms['installation_timing']) => ({ free: 'Gratis', before_install: 'Sebelum pemasangan', after_install: 'Sesudah pemasangan' })[value];

export type Subscription = Omit<Terms, 'name' | 'available'> & { id: string; product_id: string; product_revision: number; product_name: string; status: 'pending_installation' | 'active' | 'cancelled' | 'legacy_unbound' | 'terminating' | 'terminated'; activated_at: string | null; assigned_user_id?: string | null; assignment_version?: number };
export type OrderStatus = 'pending_approval' | 'awaiting_installation_payment' | 'ready_for_provisioning' | 'cancelled';
export type InstallationOrder = { id: string; subscription_id: string; installation_fee_idr: number; installation_timing: Terms['installation_timing']; override_reason: string | null; status: OrderStatus; version: number; approved_at: string | null; cancel_reason: string | null; customer_name: string; location_label: string; product_name: string; product_revision: number; subscription_status: Subscription['status'] };
export const orderLabels: Record<OrderStatus, string> = { pending_approval: 'Menunggu persetujuan', awaiting_installation_payment: 'Menunggu pembayaran pemasangan', ready_for_provisioning: 'Lolos persetujuan biaya', cancelled: 'Dibatalkan' };

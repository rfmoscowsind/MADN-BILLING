export type Terms = {
    name: string; billing_mode: 'prepaid' | 'postpaid'; access_type: 'pppoe' | 'ipoe' | 'static';
    monthly_price_idr: number; download_kbps: number; upload_kbps: number; installation_fee_idr: number;
    installation_timing: 'free' | 'before_install' | 'after_install'; available: boolean;
};
export type Revision = Terms & { product_id: string; revision: number };
export type Product = Revision & { id: string; code: string };
export type Page<T> = { data: T[]; current_page: number; last_page: number; total: number };
export const rupiah = (value: number) => new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }).format(value);
export const timingLabel = (value: Terms['installation_timing']) => ({ free: 'Gratis', before_install: 'Sebelum pemasangan', after_install: 'Sesudah pemasangan' })[value];

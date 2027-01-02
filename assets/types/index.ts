export type PackageSlug = 'starter' | 'standard' | 'premium';

export interface PackageDto {
  slug: PackageSlug;
  name: string;
  oneShotPrice: number;
  monthlyPrice: number;
  maxPages: number;
  features: PackageFeature[];
  highlighted: boolean;
}

export interface PackageFeature {
  label: string;
  /** Missing: the French label is shown. */
  labelEn?: string;
  included: boolean;
}

export interface ContactPayload {
  name: string;
  email: string;
  message: string;
  website?: string;
}

export interface QuotePayload {
  package: PackageSlug;
  clientName: string;
  clientCompany?: string;
  clientEmail: string;
  clientPhone: string;
  clientAddress: string;
  projectDescription: string;
  options?: Record<string, number>;
  website?: string;
  locale?: 'fr' | 'en';
}

export type QuoteStatus = 'pending' | 'accepted' | 'signed' | 'deposit_paid' | 'active' | 'declined' | 'cancelled';

/** `POST /api/quotes` — the request is recorded, nothing is charged. */
export interface QuoteCreatedResponse {
  id: string;
  status: 'pending';
}

/** `GET /api/quotes/{id}` — public, token-less: no personal data beyond the masked email. */
export interface QuoteSummary {
  id: string;
  status: QuoteStatus;
  maskedEmail: string;
}

/** `GET /api/quotes/{id}/payment?t=` (also returned by `POST …/sign`). Amounts in CAD cents. */
export interface QuotePaymentView {
  id: string;
  status: QuoteStatus;
  expired: boolean;
  locale: 'fr' | 'en';
  clientName: string;
  package: { slug: PackageSlug; name: string; maxPages: number };
  totalOneShot: number;
  totalMonthly: number;
  deposit: number;
  dueNow: number;
  adminMessage: string | null;
  expiresAt: string | null;
  cgvVersion: string;
  signature: { signerName: string; signedAt: string } | null;
}

export interface QuoteSignPayload {
  signerName: string;
  accepted: boolean;
  /** PNG data URL drawn by the client. */
  signature: string;
}

export interface QuoteCheckoutResponse {
  checkoutUrl: string;
}

/** Row of `GET /api/admin/quotes`. */
export interface AdminQuoteListItem {
  id: string;
  package: PackageSlug;
  clientName: string;
  clientEmail: string;
  status: QuoteStatus;
  totalOneShot: number;
  totalMonthly: number;
  createdAt: string;
  paymentLinkExpired: boolean;
  origin: QuoteOrigin;
  clientUnsubscribed: boolean;
}

export type QuoteOrigin = 'web' | 'phone';

export interface ContactMessageDto {
  id: number;
  name: string;
  email: string;
  message: string;
  status: 'unread' | 'read' | 'archived';
  createdAt: string;
}

export interface ProfileDto {
  bio: string;
  bioEn: string | null;
  stack: string[];
  links: Record<string, string>;
  photoUrl: string | null;
}

export interface AdminUserDto {
  email: string;
  roles: string[];
}

/** Public unsubscribe page (`GET|POST /api/unsubscribe/{id}/{signature}`). */
export interface UnsubscribeState {
  maskedEmail: string;
  unsubscribed: boolean;
}

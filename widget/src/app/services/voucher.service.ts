import { Injectable, inject } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable, catchError, of } from 'rxjs';

import { environment } from '../../environments/environment';

export interface GutscheinDesignSettings {
  title:        string;
  subtitle:     string;
  btnLabel:     string;
  fontFamily:   string;
  fontSize:     string;
  bgMode:       'color' | 'image';
  bgColor:      string;
  bgImage:      string | null;
  /**
   * Hintergrundfarbe der Gutschein-Kachel. Optional, `null`/fehlend =
   * Automatik: die Kachel leitet sich aus bgColor ab (bisheriges Verhalten).
   */
  cardColor?:   string | null;
  colorPrimary: string;
  colorText:    string;
  radius:       string;
}

export interface VoucherWidgetConfig {
  restaurantName:       string;
  gutscheinDesign?:     GutscheinDesignSettings;
  colorPrimary?:        string;
  logoUrl?:             string;
  stripePublishableKey?: string;
  postalEnabled?:        boolean;
  postalShippingCost?:   number | null;
}

export interface VoucherDesignImage {
  id:     string;
  name:   string;
  url:    string;
  active: boolean;
}

export interface PostalAddress {
  name:    string;
  street:  string;
  zip:     string;
  city:    string;
  country: string;
}

export interface PurchaseVoucherDto {
  amount:          number;
  recipientName:   string;
  recipientEmail?: string;
  message?:        string;
  buyerName:       string;
  buyerEmail:      string;
  imageId?:        string;
  emailTo:         ('recipient' | 'buyer')[];
  deliveryMethod:  'email' | 'post';
  postalAddress?:  PostalAddress;
}

export interface PurchasedVoucher {
  code:           string;
  amount:         number;
  recipientName:  string;
  expiresAt:      string;  // YYYY-MM-DD
  deliveryMethod: 'email' | 'post';
  postalAddress?: PostalAddress | null;
}

/**
 * Antwort auf /purchase: Ist für den Tenant Stripe konfiguriert, wird der
 * Gutschein noch NICHT aktiv angelegt (requiresPayment=true) — der Server legt
 * ihn nur als 'pending_payment' an und gibt einen Token zurück, mit dem
 * anschließend ein PaymentIntent erzeugt wird. Erst der Stripe-Webhook
 * aktiviert den Gutschein serverseitig nach bestätigter Zahlung. Ohne Stripe
 * (Tenant kassiert offline) ist der Gutschein sofort aktiv (requiresPayment=false).
 */
export type PurchaseResponse =
  | ({ requiresPayment: false } & PurchasedVoucher)
  | { requiresPayment: true; token: string };

export interface VoucherStatusResponse {
  status:          string; // 'active' | 'pending_payment' | 'expired' | ...
  code:            string | null; // nur bei status === 'active' gesetzt
  amount:          number;
  recipientName:   string;
  expiresAt:       string;
  deliveryMethod:  'email' | 'post' | 'post_shipped';
  postalAddress:   PostalAddress | null;
}

@Injectable({ providedIn: 'root' })
export class VoucherService {
  private readonly http = inject(HttpClient);
  private readonly base = `${environment.apiUrl}/widget/vouchers`;

  loadConfig(publicKey: string): Observable<VoucherWidgetConfig> {
    // TODO: GET /widget/vouchers/config/:key  →  { restaurantName, colorPrimary?, logoUrl? }
    return this.http.get<VoucherWidgetConfig>(`${this.base}/config/${publicKey}`).pipe(
      catchError(() => of({ restaurantName: 'Restaurant' }))
    );
  }

  loadImages(publicKey: string): Observable<VoucherDesignImage[]> {
    // TODO: GET /widget/vouchers/images?key=...  →  VoucherDesignImage[]
    return this.http.get<VoucherDesignImage[]>(`${this.base}/images?key=${publicKey}`).pipe(
      catchError(() => of([]))
    );
  }

  purchase(publicKey: string, dto: PurchaseVoucherDto): Observable<PurchaseResponse> {
    return this.http.post<PurchaseResponse>(`${this.base}/purchase?key=${publicKey}`, dto);
  }

  createPaymentIntent(publicKey: string, voucherToken: string): Observable<{ client_secret: string; amount_cents: number; currency: string }> {
    return this.http.post<{ client_secret: string; amount_cents: number; currency: string }>(
      `${this.base}/payment-intent?key=${publicKey}`,
      { voucher_token: voucherToken },
    );
  }

  /** Wird nach Rückkehr vom Stripe-Redirect gepollt, bis der Webhook den Gutschein aktiviert hat. */
  getStatus(publicKey: string, token: string): Observable<VoucherStatusResponse> {
    return this.http.get<VoucherStatusResponse>(`${this.base}/status/${token}?key=${publicKey}`);
  }
}

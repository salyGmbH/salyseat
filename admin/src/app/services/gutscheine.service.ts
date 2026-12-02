import { Injectable, inject } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable, catchError, map, of } from 'rxjs';

export type VoucherStatus = 'active' | 'redeemed' | 'expired';

export interface VoucherImage {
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

export interface Voucher {
  id:              string;
  code:            string;
  amount:          number;
  remainingAmount: number;
  buyerName:       string;
  buyerEmail:      string;
  recipientName:   string;
  recipientEmail:  string;
  message:         string;
  status:          VoucherStatus;
  deliveryMethod:  'email' | 'post' | 'post_shipped';
  postalAddress?:  PostalAddress | null;
  expiresAt:       string;   // YYYY-MM-DD
  createdAt:       string;   // ISO datetime
  redeemedAt?:     string;   // ISO datetime
}

export interface CreateVoucherDto {
  amount:         number;
  recipientName:  string;
  recipientEmail: string;
  message:        string;
  expiresAt:      string;
  /** 'recipient' = Mail an Empfänger, 'admin' = Bestätigungskopie an den erstellenden Admin-User. */
  emailTo:        ('recipient' | 'admin')[];
}

@Injectable({ providedIn: 'root' })
export class GutscheineService {
  private readonly http = inject(HttpClient);
  private readonly base = '/api/v1/admin/vouchers';

  list(): Observable<Voucher[]> {
    return this.http.get<Voucher[]>(this.base);
  }

  // performedByEmployeeNumber: Mitarbeiter-ID-Abfrage (Audit-Trail) — nur gesetzt,
  // wenn sie für die Aktion in Einstellungen → Rechte aktiviert ist.

  create(dto: CreateVoucherDto, performedByEmployeeNumber?: number): Observable<Voucher> {
    return this.http.post<Voucher>(this.base, { ...dto, performed_by_employee_number: performedByEmployeeNumber });
  }

  /** amount weglassen = kompletten Restbetrag einlösen. */
  redeem(id: string, amount?: number, performedByEmployeeNumber?: number): Observable<Voucher> {
    return this.http.put<Voucher>(`${this.base}/${id}/redeem`, {
      ...(amount != null ? { amount } : {}),
      performed_by_employee_number: performedByEmployeeNumber,
    });
  }

  delete(id: string, performedByEmployeeNumber?: number): Observable<void> {
    return this.http.delete<void>(`${this.base}/${id}`, {
      body: { performed_by_employee_number: performedByEmployeeNumber },
    });
  }

  markShipped(id: string): Observable<Voucher> {
    return this.http.patch<Voucher>(`${this.base}/${id}/mark-shipped`, {});
  }

  lookupCode(code: string): Observable<Voucher | null> {
    return this.http.get<Voucher>(`${this.base}/code/${code}`).pipe(
      catchError(() => of(null)),
    );
  }

  // ── Bilder ────────────────────────────────────────────────────────────────

  listImages(): Observable<VoucherImage[]> {
    return this.http.get<VoucherImage[]>(`${this.base}/images`);
  }

  uploadFile(file: File): Observable<string> {
    const form = new FormData();
    form.append('image', file);
    return this.http.post<{ url: string }>('/api/v1/admin/upload/image', form).pipe(
      map(r => r.url),
    );
  }

  addImage(img: Omit<VoucherImage, 'id' | 'active'>): Observable<VoucherImage> {
    return this.http.post<VoucherImage>(`${this.base}/images`, img);
  }

  toggleImage(id: string): Observable<VoucherImage> {
    return this.http.patch<VoucherImage>(`${this.base}/images/${id}/toggle`, {});
  }

  deleteImage(id: string): Observable<void> {
    return this.http.delete<void>(`${this.base}/images/${id}`);
  }

  // ── Postversand ───────────────────────────────────────────────────────────

  getPostalConfig(): Observable<{ postalEnabled: boolean; postalShippingCost: number | null }> {
    return this.http.get<{ postalEnabled: boolean; postalShippingCost: number | null }>(`${this.base}/postal-config`);
  }

  savePostalConfig(cfg: { postalEnabled: boolean; postalShippingCost: number | null }): Observable<{ postalEnabled: boolean; postalShippingCost: number | null }> {
    return this.http.patch<{ postalEnabled: boolean; postalShippingCost: number | null }>(`${this.base}/postal-config`, cfg);
  }
}

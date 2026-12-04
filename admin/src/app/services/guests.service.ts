import { Injectable, inject } from '@angular/core';
import { HttpClient, HttpParams } from '@angular/common/http';
import { EMPTY, Observable, catchError, expand, map, of } from 'rxjs';

export interface Guest {
  id: string;
  name: string;
  email: string;
  phone: string | null;
  total_reservations: number;
  no_show_count: number;
  reliability_score: number;
  cancellation_count: number;
  cancellation_rate: number;
  last_visit_at: string | null;  // 'YYYY-MM-DD'
  blocked: boolean;
  blocked_reason: string | null;
  /** Gast hat automatischen Marketing-Mails (z.B. Rückgewinnungs-Mail) widersprochen (§7 Abs. 3 UWG). */
  marketing_opt_out: boolean;
  internal_notes: string | null;
  allergies: string | null;
  gasttypen: string[];
  hinweise: string[];
  allergene: string[];
  birthday: string | null;       // 'YYYY-MM-DD'
  wedding_date: string | null;   // 'YYYY-MM-DD'
  total_revenue_cents: number;
  created_at: string;
}

export interface GuestReservation {
  id: string;
  starts_at: string;  // 'YYYY-MM-DD HH:mm'
  ends_at: string;
  party_size: number;
  status: string;
  table_number: number | null;
  guest_notes: string | null;
  admin_notes: string | null;
  venue_name: string;
}

export interface GuestListResponse {
  guests: Guest[];
  total: number;
  limit: number;
  offset: number;
}

export interface UpdateGuestDto {
  name?: string;
  email?: string | null;
  phone?: string | null;
  internal_notes?: string | null;
  allergies?: string | null;
  blocked?: boolean;
  blocked_reason?: string;
  marketing_opt_out?: boolean;
  gasttypen?: string[];
  hinweise?: string[];
  allergene?: string[];
  birthday?: string | null;
  wedding_date?: string | null;
}

/** Zielfelder des CSV-Imports — Keys wie GuestImportColumns im Backend. */
export type GuestImportField =
  | 'email' | 'name' | 'first_name' | 'last_name' | 'phone' | 'birthday' | 'wedding_date'
  | 'allergies' | 'internal_notes' | 'gasttypen' | 'hinweise' | 'marketing_consent';

export interface GuestImportResult {
  dry_run: boolean;
  rows: number;
  created: number;
  updated: number;
  unchanged: number;
  skipped: number;
  marketing_allowed: number;
  error_count: number;
  warning_count: number;
  errors: { row: number; message: string }[];
  warnings: { row: number; message: string }[];
  sample: { email: string; name: string | null; phone: string | null; birthday: string | null }[];
}

export interface GuestImportResponse {
  headers: string[];
  /** Spaltenindex → Feld */
  mapping: Record<string, GuestImportField>;
  /** null = noch keine E-Mail-Spalte zugeordnet */
  result: GuestImportResult | null;
}

@Injectable({ providedIn: 'root' })
export class GuestsService {
  private readonly http = inject(HttpClient);
  private readonly base = '/api/v1/admin/guests';

  load(params: { search?: string; limit?: number; offset?: number } = {}): Observable<GuestListResponse> {
    let qp = new HttpParams();
    if (params.search)  qp = qp.set('search', params.search);
    if (params.limit)   qp = qp.set('limit',  String(params.limit));
    if (params.offset)  qp = qp.set('offset', String(params.offset));

    return this.http.get<GuestListResponse>(this.base, { params: qp }).pipe(
      catchError(() => of({ guests: [], total: 0, limit: 100, offset: 0 }))
    );
  }

  /**
   * Lädt ALLE Gäste (ggf. gefiltert per Suche) in Paketen à 500 — mehr erlaubt
   * das Backend pro Abruf nicht. Emittiert nach jedem Paket den bisherigen
   * Stand, damit die Liste sofort sichtbar ist, während der Rest nachlädt.
   *
   * Bewusst ohne catchError: ein Fehler mitten im Laden soll sichtbar werden,
   * statt still eine unvollständige Liste (und falsche Zähler) zu liefern.
   * Doppelte (Gast während des Ladens neu angelegt → offset verschiebt sich)
   * werden per ID verworfen.
   */
  loadAll(search?: string): Observable<{ guests: Guest[]; total: number; done: boolean }> {
    const chunk = 500;
    const seen = new Set<string>();
    let acc: Guest[] = [];

    const page = (offset: number) => this.http.get<GuestListResponse>(this.base, {
      params: new HttpParams({ fromObject: { limit: chunk, offset, ...(search ? { search } : {}) } }),
    });

    return page(0).pipe(
      expand((res, i) => {
        const next = (i + 1) * chunk;
        // Abbruch: letzte Seite unvollständig oder total erreicht — zusätzlich
        // harte Obergrenze gegen Endlosschleifen bei inkonsistenten Antworten.
        return res.guests.length < chunk || next >= res.total || i >= 200 ? EMPTY : page(next);
      }),
      map((res, i) => {
        const fresh = res.guests.filter(g => !seen.has(g.id));
        fresh.forEach(g => seen.add(g.id));
        acc = [...acc, ...fresh];
        const done = res.guests.length < chunk || (i + 1) * chunk >= res.total || i >= 200;
        return { guests: acc, total: Math.max(res.total, acc.length), done };
      }),
    );
  }

  /**
   * CSV-Import. dryRun = nur prüfen (Vorschau). Ohne mapping ordnet das Backend
   * die Spalten selbst zu. Die Datei wird bei jedem Aufruf neu mitgeschickt —
   * der Server speichert sie bewusst nicht zwischen.
   */
  importCsv(file: File, opts: { dryRun: boolean; mapping?: Record<string, GuestImportField>; marketingConsent: boolean }): Observable<GuestImportResponse> {
    const form = new FormData();
    form.append('file', file);
    form.append('dry_run', opts.dryRun ? '1' : '0');
    form.append('marketing_consent', opts.marketingConsent ? '1' : '0');
    if (opts.mapping) form.append('mapping', JSON.stringify(opts.mapping));
    return this.http.post<GuestImportResponse>(`${this.base}/import`, form);
  }

  update(id: string, dto: UpdateGuestDto): Observable<Guest> {
    return this.http.patch<Guest>(`${this.base}/${id}`, dto);
  }

  delete(id: string): Observable<{ ok: boolean }> {
    return this.http.delete<{ ok: boolean }>(`${this.base}/${id}`);
  }

  loadReservations(guestId: string, upcomingOnly = false): Observable<{ reservations: GuestReservation[]; avg_party_size: number }> {
    let qp = new HttpParams();
    if (upcomingOnly) qp = qp.set('upcoming', '1');
    return this.http.get<{ reservations: GuestReservation[]; avg_party_size: number }>(
      `${this.base}/${guestId}/reservations`, { params: qp }
    ).pipe(catchError(() => of({ reservations: [], avg_party_size: 0 })));
  }

  resendEmail(
    guestId: string,
    type: 'confirmation' | 'reminder' | 'cancel' | 'no_show',
    reservationId?: string,
  ): Observable<{ sent: boolean; type: string; to: string }> {
    return this.http.post<{ sent: boolean; type: string; to: string }>(
      `${this.base}/${guestId}/resend-email`,
      { type, reservation_id: reservationId ?? '' },
    );
  }
}

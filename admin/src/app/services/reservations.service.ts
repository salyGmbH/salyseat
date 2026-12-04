import { Injectable, computed, inject, signal } from '@angular/core';
import { HttpClient, HttpParams } from '@angular/common/http';
import { Observable, catchError, map, of, tap } from 'rxjs';
import { Reservation, ReservationListResponse } from './reservation.types';

@Injectable({ providedIn: 'root' })
export class ReservationsService {
  private readonly http = inject(HttpClient);
  private readonly base = '/api/v1/admin/reservations';

  private readonly _reservations = signal<Reservation[]>([]);
  private readonly _total        = signal(0);
  private readonly _loading      = signal(false);

  readonly reservations = computed(() => this._reservations());
  readonly total        = computed(() => this._total());
  readonly loading      = computed(() => this._loading());

  loadForExport(params: { status?: string; dateFrom?: string; dateTo?: string } = {}): Observable<Reservation[]> {
    let qp = new HttpParams().set('limit', '2000');
    if (params.status)   qp = qp.set('status',    params.status);
    if (params.dateFrom) qp = qp.set('date_from',  params.dateFrom);
    if (params.dateTo)   qp = qp.set('date_to',    params.dateTo);
    return this.http.get<ReservationListResponse>(this.base, { params: qp }).pipe(
      map(res => res.reservations),
      catchError(() => of([])),
    );
  }

  load(params: { status?: string; date?: string; dateFrom?: string; dateTo?: string; limit?: number; offset?: number } = {}): Observable<ReservationListResponse> {
    this._loading.set(true);

    let qp = new HttpParams();
    if (params.status)   qp = qp.set('status',    params.status);
    if (params.date)     qp = qp.set('date',       params.date);
    if (params.dateFrom) qp = qp.set('date_from',  params.dateFrom);
    if (params.dateTo)   qp = qp.set('date_to',    params.dateTo);
    if (params.limit)    qp = qp.set('limit',      String(params.limit));
    if (params.offset)   qp = qp.set('offset',     String(params.offset));

    return this.http.get<ReservationListResponse>(this.base, { params: qp }).pipe(
      tap(res => {
        this._reservations.set(res.reservations);
        this._total.set(res.total);
        this._loading.set(false);
      }),
      catchError(() => {
        this._loading.set(false);
        return of({ reservations: [], total: 0, limit: 50, offset: 0 });
      }),
    );
  }

  confirm(id: string): Observable<Reservation> {
    return this.http.patch<Reservation>(`${this.base}/${id}/confirm`, {}).pipe(
      tap(updated => this._reservations.update(rs => rs.map(r => r.id === id ? updated : r))),
    );
  }

  markNoShow(id: string): Observable<Reservation> {
    return this.http.patch<Reservation>(`${this.base}/${id}/no-show`, {}).pipe(
      tap(updated => this._reservations.update(rs => rs.map(r => r.id === id ? updated : r))),
    );
  }

  cancel(id: string): Observable<Reservation> {
    return this.http.patch<Reservation>(`${this.base}/${id}/cancel`, {}).pipe(
      tap(updated => this._reservations.update(rs => rs.map(r => r.id === id ? updated : r))),
    );
  }

  complete(id: string): Observable<Reservation> {
    return this.http.patch<Reservation>(`${this.base}/${id}/complete`, {}).pipe(
      tap(updated => this._reservations.update(rs => rs.map(r => r.id === id ? updated : r))),
    );
  }

  reopen(id: string): Observable<Reservation> {
    return this.http.patch<Reservation>(`${this.base}/${id}/reopen`, {}).pipe(
      tap(updated => this._reservations.update(rs => rs.map(r => r.id === id ? updated : r))),
    );
  }

  update(id: string, payload: {
    guest_name?: string;
    party_size?: number;
    starts_at?: string;
    duration_minutes?: number;
    guest_phone?: string;
    notes?: string;
    /** null = Tisch entziehen, number = Tisch zuweisen */
    table_id?: number | null;
    /** UUID des Ziel-Venues — verschiebt die Reservierung in einen anderen Raum */
    venue_id?: string;
    /** Mitarbeiter-ID-Abfrage (Audit-Trail) — nur gesetzt wenn der Schalter aktiv ist. */
    performed_by_employee_number?: number;
  }): Observable<Reservation> {
    return this.http.patch<Reservation>(`${this.base}/${id}`, payload).pipe(
      tap(updated => this._reservations.update(rs => rs.map(r => r.id === id ? updated : r))),
    );
  }

  loadForVenue(venueId: string, date: string): Observable<Reservation[]> {
    const qp = new HttpParams().set('date', date).set('limit', '200');
    return this.http.get<ReservationListResponse>(this.base, { params: qp }).pipe(
      map(res => res.reservations.filter(r => r.venue_id === venueId)),
      catchError(() => of([])),
    );
  }

  create(payload: {
    venue_id: string;
    guest_name: string;
    guest_email?: string;
    guest_phone?: string;
    party_size: number;
    starts_at: string;
    notes?: string;
    duration_minutes?: number;
    table_id?: number;
    /** Mehrfach-Tischauswahl (zusammengelegte Tische) — table_id bleibt der erste Eintrag. */
    table_ids?: number[];
    source?: 'online' | 'admin' | 'walk_in' | 'pms';
    room_number?: string;
    /** Mitarbeiter-ID-Abfrage (Audit-Trail) — nur gesetzt wenn der Schalter aktiv ist. */
    performed_by_employee_number?: number;
    kinder_stuehle?: number;
    /** Bewusst bestätigte Überbelegung (mehr Personen als Plätze am gewählten Tisch) — nur Admin. */
    allow_over_capacity?: boolean;
  }): Observable<Reservation> {
    return this.http.post<Reservation>(this.base, payload);
  }

  /**
   * Verfügbarkeits-Check für ein Venue/Datum(/Uhrzeit) — nutzt denselben
   * öffentlichen Endpoint wie das Buchungswidget, damit im Admin-Bereich
   * (z. B. beim manuellen Anlegen einer Reservierung) live geprüft werden
   * kann, wie viele Kinderstühle im gewählten Zeitfenster noch frei sind.
   * `excludeReservationId` verhindert, dass eine gerade bearbeitete
   * Reservierung ihre eigene Buchung selbst blockiert.
   */
  checkAvailability(venueId: string, date: string, time?: string, excludeReservationId?: string): Observable<{ bookedKinderStuehle?: number }> {
    let qp = new HttpParams().set('venue_id', venueId).set('date', date);
    if (time)                qp = qp.set('time', time);
    if (excludeReservationId) qp = qp.set('exclude_reservation_id', excludeReservationId);
    return this.http.get<{ bookedKinderStuehle?: number }>('/api/v1/widget/availability', { params: qp }).pipe(
      catchError(() => of({ bookedKinderStuehle: 0 })),
    );
  }
}

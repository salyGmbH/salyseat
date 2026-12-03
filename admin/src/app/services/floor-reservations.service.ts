import { Injectable, computed, inject, signal } from '@angular/core';
import { HttpClient, HttpParams } from '@angular/common/http';
import { Observable, of } from 'rxjs';
import { map } from 'rxjs/operators';
import { FloorReservation, FloorReservationStatus, STATUS_LABELS } from './floor-reservation.types';
import { Reservation, ReservationListResponse } from './reservation.types';

@Injectable({ providedIn: 'root' })
export class FloorReservationsService {
  private readonly http = inject(HttpClient);
  private readonly BASE = '/api/v1/admin/reservations';

  private readonly _reservations    = signal<FloorReservation[]>([]);
  readonly reservations = computed(() => this._reservations());

  /** Zeigt einen Fehler an, wenn ein Status-Sync mit dem Backend fehlschlägt (siehe setStatus()). */
  readonly syncError = signal<string | null>(null);

  /** Wird während eines Timeline-Drags auf true gesetzt — pausiert Status-Heartbeat-Checks. */
  private _dragging = false;
  get isDragging(): boolean { return this._dragging; }
  beginDrag(): void { this._dragging = true; }
  endDrag():   void { this._dragging = false; }

  /**
   * Backend-IDs von Reservierungen, die der Nutzer manuell "gelöscht" hat
   * (z. B. abgeschlossene / stornierte aus dem Tischplan entfernt).
   * loadForVenue() importiert diese nicht erneut.
   */
  private readonly _hiddenBackendIds = new Set<string>();

  /**
   * Schutz gegen "Lost Update": loadForVenue() wird inzwischen aus mehreren
   * Quellen parallel angestoßen (Datumswechsel-Effect, Live-Polling,
   * Tab-Rückkehr). Bei schwankender Latenz (z. B. Backend unter Last mit
   * vielen gleichzeitigen Nutzern) kann eine ältere Anfrage später antworten
   * als eine neuere für dieselbe Raum/Datum-Kombination — ohne diese Prüfung
   * würde die veraltete Antwort den bereits aktuelleren Stand überschreiben.
   * Key = "venueId|date", damit unabhängige Anfragen für andere Räume/Tage
   * (z. B. Hauptkalender vs. Dialog-Datum) sich nicht gegenseitig blockieren.
   */
  private readonly _loadSeq = new Map<string, number>();

  /**
   * Lädt alle Reservierungen für ein Venue an einem Datum vom Backend.
   * Bestehende transiente Zustände (late, expired) werden beibehalten.
   */
  loadForVenue(venueId: string, date: string): Observable<void> {
    const key = `${venueId}|${date}`;
    const seq = (this._loadSeq.get(key) ?? 0) + 1;
    this._loadSeq.set(key, seq);

    const params = new HttpParams().set('date', date).set('limit', '200');
    return this.http.get<ReservationListResponse>(this.BASE, { params }).pipe(
      map(res => {
        if (this._loadSeq.get(key) !== seq) return; // veraltete Antwort verwerfen

        const incoming = res.reservations
          .filter(r => r.venue_id === venueId)
          .filter(r => !this._hiddenBackendIds.has(r.id))
          .map(r => this.fromBackend(r, venueId));

        this._reservations.update(existing => {
          const byBackendId = new Map(existing.map(r => [r.backendId, r]));

          const merged = incoming.map(remote => {
            const local = remote.backendId ? byBackendId.get(remote.backendId) : undefined;
            if (!local) return remote;
            // Transiente UI-Zustände (late, expired) beibehalten —
            // sie sind nicht im Backend gespeichert
            const keepLocal = local.status === 'late' || local.status === 'expired';
            if (keepLocal) return { ...remote, status: local.status };
            // checkedOutAt kommt vom Backend (checked_out_at). Der lokale Wert
            // dient nur als Überbrückung direkt nach dem Auschecken, solange die
            // Antwort mit dem gespeicherten Zeitpunkt noch nicht geladen ist.
            return remote.checkedOutAt === undefined && local.checkedOutAt !== undefined
              ? { ...remote, checkedOutAt: local.checkedOutAt }
              : remote;
          });

          // Optimistisch angelegte Einträge (noch kein backendId) beibehalten
          const incomingIds = new Set(incoming.map(r => r.backendId).filter(Boolean));
          const optimistic = existing.filter(
            r => !r.backendId && r.roomId === venueId && r.date === date,
          );

          return [...merged, ...optimistic];
        });
      }),
    );
  }

  forRoomAndDate(roomId: string, date: string): FloorReservation[] {
    return this._reservations()
      .filter(r => r.roomId === roomId && r.date === date)
      .sort((a, b) => a.time.localeCompare(b.time));
  }

  forRoom(roomId: string): FloorReservation[] {
    return this._reservations().filter(r => r.roomId === roomId);
  }

  /**
   * Fügt eine Reservierung optimistisch hinzu (vor Backend-Antwort).
   * Nach erfolgreichem Backend-Create muss update() mit der backendId aufgerufen werden.
   */
  add(input: Omit<FloorReservation, 'id' | 'createdAt' | 'updatedAt'> & {
    status?: FloorReservationStatus;
  }): FloorReservation {
    const now = Date.now();
    const reservation: FloorReservation = {
      ...input,
      id:        crypto.randomUUID(),
      status:    input.status ?? 'upcoming',
      createdAt: now,
      updatedAt: now,
    };
    this._reservations.update(rs => [...rs, reservation]);
    return reservation;
  }

  /** Lokales Patch — kein Backend-Sync. Für backendId-Setzen nach Erstellung, etc. */
  update(id: string, patch: Partial<FloorReservation>): void {
    this._reservations.update(rs =>
      rs.map(r => r.id === id ? { ...r, ...patch, updatedAt: Date.now() } : r),
    );
  }

  /**
   * Setzt den Status — lokal sofort (optimistic), Backend async falls backendId vorhanden.
   * late und expired sind rein lokale UI-Zustände und werden nicht ans Backend gesendet.
   */
  setStatus(
    id: string,
    status: FloorReservationStatus,
    performedBy?: { employeeNumber: number; name: string },
  ): void {
    const res = this._reservations().find(r => r.id === id);
    const prevStatus       = res?.status;
    const prevCheckedOutAt = res?.checkedOutAt;
    const now = Date.now();
    this._reservations.update(rs =>
      rs.map(r => r.id === id
        ? {
            ...r,
            status,
            updatedAt: now,
            // Realer Check-out-Zeitpunkt separat festhalten — updatedAt wird
            // sonst bei jedem Reload/Patch überschrieben (siehe loadForVenue()).
            // Spiegelt Reservation::startCleanup()/seat() im Backend: zurück aus
            // "completed" (Undo von "Tisch frei") behält den alten Zeitpunkt,
            // erneutes Einchecken (Undo von "Abschließen") löscht ihn.
            checkedOutAt: status === 'cleanup'
              ? (r.status === 'completed' && r.checkedOutAt ? r.checkedOutAt : now)
              : status === 'seated' ? undefined : r.checkedOutAt,
          }
        : r),
    );

    if (res?.backendId && this.isSyncableStatus(status)) {
      this.syncStatus(res.backendId, status, performedBy).subscribe({
        error: (err) => {
          console.warn(`Status-Sync fehlgeschlagen: ${status} für ${res.backendId}`);
          // Optimistische Änderung zurücknehmen, da das Backend sie nicht übernommen hat.
          if (prevStatus !== undefined) {
            this._reservations.update(rs =>
              rs.map(r => r.id === id
                ? { ...r, status: prevStatus, checkedOutAt: prevCheckedOutAt, updatedAt: Date.now() }
                : r),
            );
          }
          // Konkreten Grund des Servers zeigen (z. B. "Tisch #4 ist im gewählten
          // Zeitraum bereits belegt.") statt nur der allgemeinen Meldung.
          const reason: string | undefined = err?.error?.error;
          this.syncError.set(
            reason
              ? `${reason} Status "${STATUS_LABELS[status]}" wurde zurückgenommen.`
              : `Status "${STATUS_LABELS[status]}" konnte nicht gespeichert werden — wurde zurückgenommen.`,
          );
          setTimeout(() => this.syncError.set(null), 5000);
        },
      });
    }
  }

  remove(id: string): void {
    const res = this._reservations().find(r => r.id === id);
    // Verhindert, dass loadForVenue() die Reservierung beim nächsten Sync
    // erneut importiert (relevant für completed / cancelled / no-show)
    if (res?.backendId) {
      this._hiddenBackendIds.add(res.backendId);
    }
    this._reservations.update(rs => rs.filter(r => r.id !== id));
  }

  removeForRoom(roomId: string): void {
    this._reservations.update(rs => rs.filter(r => r.roomId !== roomId));
  }

  // ── Intern ──────────────────────────────────────────────────────────

  private fromBackend(br: Reservation, venueId: string): FloorReservation {
    const time            = br.starts_at.substring(11, 16);
    const date            = br.starts_at.substring(0, 10);
    const durationMinutes = Math.round(
      (new Date(br.ends_at).getTime() - new Date(br.starts_at).getTime()) / 60_000,
    );

    return {
      id:                 br.id,
      backendId:          br.id,
      roomId:             venueId,
      guestName:          br.guest_name,
      guestFirstName:     br.guest_first_name    ?? undefined,
      occasion:           br.occasion            ?? undefined,
      partySize:          br.party_size,
      date,
      time,
      durationMinutes,
      tableId:            br.table_number ?? undefined,
      tableIds:           (br as any).table_ids?.length ? (br as any).table_ids : (br.table_number ? [br.table_number] : undefined),
      status:             this.mapBackendStatus(br.status, br.table_number),
      notes:              br.guest_notes          ?? undefined,
      phone:              br.guest_phone          ?? undefined,
      gasttypen:          br.guest_gasttypen      ?? [],
      hinweise:           br.guest_hinweise       ?? [],
      guestId:            br.guest_id             ?? undefined,
      guestEmail:         br.guest_email,
      guestInternalNotes: br.guest_internal_notes ?? undefined,
      guestBlocked:       br.guest_blocked        ?? false,
      guestBlockedReason: br.guest_blocked_reason ?? undefined,
      guestNoShowCount:    br.guest_no_show_count   ?? 0,
      paymentStatus:       (br as any).payment_status        ?? null,
      paymentCaptureMethod:(br as any).payment_capture_method ?? null,
      source:              (br as any).source               ?? null,
      hotelRoomNumber:     (br as any).hotel_room_number    ?? null,
      packages:            (br.packages ?? []).map(p => ({
        packageId:      p.package_id,
        packageName:    p.package_name,
        pricePerPerson: p.price_per_person,
        quantity:       p.quantity,
      })),
      kinderStuehle:       br.kinder_stuehle ?? 0,
      preorderItems:       (br.preorder_items ?? []).map(i => ({ dishName: i.dish_name, quantity: i.quantity })),
      createdAt:           new Date(br.created_at).getTime(),
      updatedAt:          Date.now(),
      checkedOutAt:        br.checked_out_at ? new Date(br.checked_out_at).getTime() : undefined,
    };
  }

  private mapBackendStatus(
    status: string,
    tableNumber: number | null,
  ): FloorReservationStatus {
    switch (status) {
      case 'confirmed': return 'confirmed';
      case 'seated':    return 'seated';
      case 'cleanup':   return 'cleanup';
      case 'completed': return 'completed';
      case 'cancelled': return 'cancelled';
      case 'no_show':   return 'no-show';
      // pending: Tisch zugewiesen → confirmed, sonst upcoming
      default:          return tableNumber ? 'confirmed' : 'upcoming';
    }
  }

  /** late und expired sind transiente UI-Zustände — kein Backend-Sync */
  private isSyncableStatus(status: FloorReservationStatus): boolean {
    return status !== 'late' && status !== 'expired';
  }

  capturePayment(backendId: string, performedBy?: { employeeNumber: number }): Observable<unknown> {
    const body = performedBy ? { performed_by_employee_number: performedBy.employeeNumber } : {};
    return this.http.post(`${this.BASE}/${backendId}/payment/capture`, body).pipe(
      map(() => {
        this._reservations.update(rs =>
          rs.map(r => r.backendId === backendId ? { ...r, paymentStatus: 'captured', updatedAt: Date.now() } : r)
        );
      }),
    );
  }

  releasePayment(backendId: string, performedBy?: { employeeNumber: number }): Observable<unknown> {
    const body = performedBy ? { performed_by_employee_number: performedBy.employeeNumber } : {};
    return this.http.post(`${this.BASE}/${backendId}/payment/release`, body).pipe(
      map(() => {
        this._reservations.update(rs =>
          rs.map(r => r.backendId === backendId ? { ...r, paymentStatus: 'released', updatedAt: Date.now() } : r)
        );
      }),
    );
  }

  private syncStatus(
    backendId: string,
    status: FloorReservationStatus,
    performedBy?: { employeeNumber: number; name: string },
  ): Observable<unknown> {
    const base = `${this.BASE}/${backendId}`;
    // Mitarbeiter-ID-Abfrage (Audit-Trail): wird von allen Status-Endpoints ausgewertet;
    // ohne Angabe protokolliert das Backend nur den eingeloggten User.
    const body = performedBy ? { performed_by_employee_number: performedBy.employeeNumber } : {};
    switch (status) {
      case 'confirmed': return this.http.patch(`${base}/confirm`,  body);
      case 'seated':    return this.http.patch(`${base}/seat`,     body);
      case 'cleanup':   return this.http.patch(`${base}/cleanup`,  body);
      case 'completed': return this.http.patch(`${base}/complete`, body);
      case 'cancelled': return this.http.patch(`${base}/cancel`,   body);
      case 'no-show':   return this.http.patch(`${base}/no-show`,  body);
      case 'upcoming':  return this.http.patch(`${base}/reopen`,   body);
      default:          return of(null);
    }
  }
}

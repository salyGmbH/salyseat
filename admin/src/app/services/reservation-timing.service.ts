import { Injectable, computed, effect, inject, signal, untracked } from '@angular/core';
import {
  DEFAULT_RESERVATION_TIMING,
  ReservationTimingSettings,
  TenantSettingsService,
} from './tenant-settings.service';
import { FloorReservationsService } from './floor-reservations.service';
import { FloorReservation } from './floor-reservation.types';

/**
 * Zentraler Service rund um Reservierungs-Timing:
 *
 *   • Lädt + persistiert die Timing-Einstellungen (Standard-Dauer,
 *     Auto-Expire, Clean-up) via TenantSettingsService.
 *   • Stellt sie als Signals bereit, damit UI + andere Services live
 *     darauf reagieren können.
 *   • Hält einen Heartbeat-Timer am Laufen, der jede Minute geprüft,
 *     ob eingecheckte Reservierungen ihre Standard-Dauer überschritten
 *     haben — dann wird der Status auf "expired" gesetzt.
 *
 * Hinweis: Die eigentliche Slot-Verfügbarkeitsprüfung im Widget
 * (= effektives Belegungsende = Start + Dauer + Clean-up) sollte später
 * den Helper {@link occupancyEndMs} nutzen.
 */
@Injectable({ providedIn: 'root' })
export class ReservationTimingService {
  private readonly tenantSettings = inject(TenantSettingsService);
  private readonly reservations   = inject(FloorReservationsService);

  /** Aktuelle Timing-Einstellungen — startet mit Defaults, wird aus Backend überschrieben. */
  private readonly _settings = signal<ReservationTimingSettings>({
    ...DEFAULT_RESERVATION_TIMING,
  });
  readonly settings = computed(() => this._settings());

  /** Schnelle Einzel-Selektoren für die UI. */
  readonly defaultDurationMinutes = computed(() => this._settings().defaultDurationMinutes);
  readonly autoExpireEnabled      = computed(() => this._settings().autoExpireEnabled);
  readonly cleanupEnabled         = computed(() => this._settings().cleanupEnabled);
  readonly cleanupMinutes         = computed(() => this._settings().cleanupMinutes);

  /** Heartbeat — jede Minute Status-Übergänge prüfen. Stoppt nicht (App-weit aktiv). */
  private timerHandle: ReturnType<typeof setInterval> | null = null;

  /** Aktueller Zeitstempel — wird jede Minute aktualisiert, damit die UI live reagiert. */
  readonly now = signal<number>(Date.now());

  constructor() {
    this.tenantSettings.load().subscribe(s => {
      if (s.reservationTiming) {
        this._settings.set({ ...DEFAULT_RESERVATION_TIMING, ...s.reservationTiming });
      }
      // Nach Settings-Load nochmal prüfen (Settings beeinflussen autoExpire)
      untracked(() => this.runExpiryCheck());
    });

    // Reaktiver Check: läuft sofort wenn Reservierungen geladen/geändert werden.
    // Dadurch werden abgelaufene RVs direkt nach dem Backend-Load erkannt,
    // ohne auf den nächsten 60s-Tick warten zu müssen.
    effect(() => {
      const _ = this.reservations.reservations(); // Signal-Abhängigkeit registrieren
      untracked(() => this.runExpiryCheck());
    });

    this.startHeartbeat();
  }

  // ──────────────────────────────────────────────────────────────────────
  //  Persistenz
  // ──────────────────────────────────────────────────────────────────────
  /**
   * Settings lokal updaten und ans Backend schicken. Das Local-Update
   * passiert sofort (Optimistic UI), das HTTP-Save läuft im Hintergrund.
   * Wichtig: Wir senden den kompletten zuletzt gesehenen Tenant-Snapshot,
   * damit Status-Farben & Co. erhalten bleiben (Backend = PUT-Replace).
   */
  save(patch: Partial<ReservationTimingSettings>): void {
    const next: ReservationTimingSettings = { ...this._settings(), ...patch };
    this._settings.set(next);
    this.tenantSettings.save({ ...this.tenantSettings.snapshot, reservationTiming: next }).subscribe();
  }

  // ──────────────────────────────────────────────────────────────────────
  //  Helper für Slot-Berechnung & Auto-Expire
  // ──────────────────────────────────────────────────────────────────────

  /**
   * Liefert den Reservierungs-Start als JS-Date.
   * Erwartet date = "YYYY-MM-DD", time = "HH:MM".
   */
  startMs(res: Pick<FloorReservation, 'date' | 'time'>): number {
    const [y, m, d] = res.date.split('-').map(n => parseInt(n, 10));
    const [hh, mm]  = res.time.split(':').map(n => parseInt(n, 10));
    return new Date(y, (m || 1) - 1, d || 1, hh || 0, mm || 0, 0, 0).getTime();
  }

  /**
   * Reines "Reservierungsende" = Start + (gespeicherte Dauer ?? Default).
   * Die individuelle Reservierung kann eine eigene Dauer mitbringen —
   * dann hat die Vorrang vor dem globalen Default.
   */
  reservationEndMs(res: FloorReservation): number {
    const dur = res.durationMinutes && res.durationMinutes > 0
      ? res.durationMinutes
      : this.defaultDurationMinutes();
    return this.startMs(res) + dur * 60_000;
  }

  /**
   * Effektives "Tisch-frei-ab" = Reservierungsende + Clean-up (falls aktiv).
   * Diesen Wert nutzt das Widget, um den Tisch wieder als buchbar zu zeigen.
   */
  occupancyEndMs(res: FloorReservation): number {
    const base = this.reservationEndMs(res);
    return this.cleanupEnabled() ? base + this.cleanupMinutes() * 60_000 : base;
  }

  /** Ist die Reservierung bezogen auf den aktuellen Zeitpunkt abgelaufen? */
  isExpired(res: FloorReservation, now: number = Date.now()): boolean {
    return now >= this.reservationEndMs(res);
  }

  /**
   * Wie viele Minuten ist die Clean-up-Zeit einer Reservierung im Status
   * "cleanup" bereits überschritten? `null` = nicht überfällig (anderer
   * Status, Clean-up deaktiviert oder Zeit läuft noch).
   *
   * Es gibt bewusst KEINEN automatischen Abschluss: "cleanup" bleibt stehen,
   * bis das Personal den Tisch selbst freigibt. Überschrittene Clean-up-Zeit
   * wird nur sichtbar gemacht (Blinken + "+X min" in der Reservierungsliste).
   * Maßstab ist der reale Check-out (checkedOutAt), Fallback updatedAt für
   * Daten nach einem Reload — dasselbe wie in raum-detail (effectiveEndEpoch).
   */
  cleanupOverdueMinutes(res: FloorReservation, now: number = Date.now()): number | null {
    if (res.status !== 'cleanup' || !this.cleanupEnabled()) return null;
    const dueAt = (res.checkedOutAt ?? res.updatedAt) + this.cleanupMinutes() * 60_000;
    return now >= dueAt ? Math.floor((now - dueAt) / 60_000) : null;
  }

  // ──────────────────────────────────────────────────────────────────────
  //  Auto-Expire-Heartbeat
  // ──────────────────────────────────────────────────────────────────────
  private startHeartbeat(): void {
    if (this.timerHandle) return;
    // Sofort einmal prüfen, danach jede Minute.
    this.runExpiryCheck();
    this.timerHandle = setInterval(() => {
      this.now.set(Date.now());
      this.runExpiryCheck();
    }, 60_000);
  }

  /**
   * Öffentlicher Trigger, um Status-Übergänge sofort neu zu berechnen —
   * z. B. direkt nach dem manuellen Bearbeiten einer Reservierung (Uhrzeit
   * geändert), statt bis zu 60s auf den nächsten Heartbeat-Tick zu warten.
   */
  recomputeNow(): void {
    this.runExpiryCheck();
  }

  /**
   * Heartbeat-Logik — Status-Übergänge jede Minute:
   *
   *   confirmed / upcoming → 'late':
   *     Reservierungszeit ist erreicht, Gast noch nicht eingecheckt.
   *
   *   confirmed / upcoming / late → 'expired':
   *     Nicht nur die Startzeit, sondern das komplette Reservierungsfenster
   *     (Start + Dauer) ist vorbei — Gast wurde nie eingecheckt. Zählt genauso
   *     als "Überfällig" wie eine eingecheckte RV mit abgelaufener Dauer, statt
   *     unbegrenzt als "Verspätet" stehen zu bleiben.
   *
   *   seated → 'expired':
   *     Reservierungsdauer abgelaufen (nur wenn autoExpireEnabled).
   *
   *   cleanup bleibt bewusst stehen (kein Auto-Abschluss), siehe
   *   cleanupOverdueMinutes().
   */
  private runExpiryCheck(): void {
    // Während eines Drag-Vorgangs keine Status-Übergänge auslösen —
    // sonst wird eine RV die kurz auf einer vergangenen Uhrzeit landet
    // fälschlicherweise auf "Abgelaufen" / "Verspätet" gesetzt.
    if (this.reservations.isDragging) return;
    const now = Date.now();
    const list = this.reservations.reservations();
    for (const r of list) {
      // Eingecheckt → Zeit abgelaufen: Dauer überschritten
      if (this.autoExpireEnabled() && r.status === 'seated' && this.isExpired(r, now)) {
        this.reservations.setStatus(r.id, 'expired');
        continue;
      }

      // Nie eingecheckt, aber komplettes Fenster (Start + Dauer) vorbei →
      // direkt "Überfällig" statt für immer auf "Verspätet" hängen zu bleiben.
      if (this.autoExpireEnabled()
          && (r.status === 'confirmed' || r.status === 'upcoming' || r.status === 'late')
          && this.isExpired(r, now)) {
        this.reservations.setStatus(r.id, 'expired');
        continue;
      }

      // Bevorstehend → Verspätet: Reservierungszeit ist jetzt überschritten
      if ((r.status === 'confirmed' || r.status === 'upcoming') && now >= this.startMs(r)) {
        this.reservations.setStatus(r.id, 'late');
        continue;
      }
    }
  }

  /** Wie viele Minuten ist der Gast bereits verspätet? */
  lateMinutes(res: FloorReservation, now: number = Date.now()): number {
    return Math.floor((now - this.startMs(res)) / 60_000);
  }

  /** Wie viele Minuten ist die Reservierungszeit bereits überschritten? */
  expiredMinutes(res: FloorReservation, now: number = Date.now()): number {
    return Math.floor((now - this.reservationEndMs(res)) / 60_000);
  }
}

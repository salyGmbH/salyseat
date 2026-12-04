import { Component, computed, effect, HostListener, inject, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { MatIconModule } from '@angular/material/icon';
import { TranslateModule } from '@ngx-translate/core';
import { ReservationTimingService } from '../../../services/reservation-timing.service';
import {
  DEFAULT_RESERVATION_TIMING,
  ReservationTimingSettings,
  TenantSettingsService,
} from '../../../services/tenant-settings.service';
import { DEFAULT_GETRAENKE_SETTINGS, GetraenkeReminderService } from '../../../services/getraenke-reminder.service';
import { DirtyTracker, HasUnsavedChanges } from '../../../shared/unsaved-changes';

interface DurationPreset {
  label: string;
  minutes: number;
}

@Component({
  selector: 'app-reservierungen',
  standalone: true,
  imports: [CommonModule, FormsModule, MatIconModule, TranslateModule],
  templateUrl: './reservierungen.component.html',
  styleUrl: './reservierungen.component.scss'
})
export class ReservierungenComponent implements HasUnsavedChanges {

  private readonly timing          = inject(ReservationTimingService);
  private readonly getraenke       = inject(GetraenkeReminderService);
  private readonly tenantSettings  = inject(TenantSettingsService);

  // ────────────────────────────────────────────────────────────────
  //  Lokales Bearbeitungs-State (initial aus dem Service gefüttert)
  // ────────────────────────────────────────────────────────────────
  defaultDuration = signal<number>(this.timing.defaultDurationMinutes());
  autoExpire      = signal<boolean>(this.timing.autoExpireEnabled());
  cleanupOn       = signal<boolean>(this.timing.cleanupEnabled());
  cleanupMinutes  = signal<number>(this.timing.cleanupMinutes());

  // ── Info-Panels (je Section) ─────────────────────────────────────────────────
  info1 = signal(false); // Standard-Reservierungsdauer
  info2 = signal(false); // Status-Auto-Wechsel
  info3 = signal(false); // Clean-up-Zeit
  info4 = signal(false); // Getränke-Erinnerung
  info5 = signal(false); // VIP-Schwelle
  info7 = signal(false); // Gast-Sperrung
  info8 = signal(false); // Rückgewinnungs-Mail

  // ── Getränke-Erinnerung ──────────────────────────────────────────────────────
  getraenkeOn      = signal<boolean>(this.getraenke.enabled());
  getraenkeMinutes = signal<number>(this.getraenke.minutes());

  // ── No-Show Auto-Block ────────────────────────────────────────────────────────
  noShowThreshold      = signal<number | null>(null);
  savedNoShowThreshold = signal<boolean>(false);
  readonly noShowPresets = [1, 2, 3, 5];

  // ── Auto-Checkout ─────────────────────────────────────────────────────────────
  autoCheckout      = signal<boolean>(false);
  savedAutoCheckout = signal<boolean>(false);
  info6             = signal(false);

  // ── Rückgewinnungs-Mail ("Wir vermissen Sie") ──────────────────────────────
  winbackEnabled       = signal<boolean>(false);
  winbackInactiveWeeks = signal<number>(8);
  winbackCooldownWeeks = signal<number>(8);
  winbackMessage        = '';
  savedWinback          = signal<boolean>(false);
  readonly winbackWeekPresets = [4, 6, 8, 12, 16];

  // ── Ungespeicherte Änderungen ────────────────────────────────────────────────
  // Jede Karte speichert NUR ihren eigenen Teil (eigene save*()-Methode). Wer
  // z. B. Dauer und Clean-up ändert, aber nur unten bei Clean-up speichert,
  // verlor die Dauer bislang still beim Verlassen der Seite. Daher pro Karte
  // vergleichen — die Keys entsprechen genau den Speichern-Buttons im Template.
  readonly dirty = new DirtyTracker({
    duration:     () => this.defaultDuration(),
    autoExpire:   () => this.autoExpire(),
    cleanup:      () => [this.cleanupOn(), this.cleanupMinutes()],
    getraenke:    () => [this.getraenkeOn(), this.getraenkeMinutes()],
    vip:          () => this.vipThresholdInput,
    winback:      () => [this.winbackEnabled(), this.winbackInactiveWeeks(), this.winbackCooldownWeeks(), this.winbackMessage],
    noShow:       () => this.noShowThreshold(),
    autoCheckout: () => this.autoCheckout(),
  });

  hasUnsavedChanges(): boolean {
    this.dirty.refresh();
    return this.dirty.anyDirty();
  }

  // Nach jeder Eingabe neu vergleichen. setTimeout, damit ngModel/(click)-Handler
  // den neuen Wert bereits übernommen haben, wenn verglichen wird.
  @HostListener('input')
  @HostListener('change')
  @HostListener('click')
  onUserInput(): void {
    setTimeout(() => this.dirty.refresh());
  }

  // Tab schließen / neu laden — deckt der Router-Guard nicht ab.
  @HostListener('window:beforeunload', ['$event'])
  onBeforeUnload(event: BeforeUnloadEvent): void {
    if (this.hasUnsavedChanges()) event.preventDefault();
  }

  constructor() {
    // Gleicher Grund/gleicher Fix wie unten: getraenkeOn/getraenkeMinutes werden
    // unten mit dem aktuellen Stand von GetraenkeReminderService initialisiert,
    // der bei frischem Reload dieser Seite noch der Default sein kann, weil der
    // eigene Backend-Load des Service noch nicht angekommen ist.
    effect(() => {
      this.getraenkeOn.set(this.getraenke.enabled());
      this.getraenkeMinutes.set(this.getraenke.minutes());
      // Kommt der Backend-Stand des Service erst nach dem Öffnen der Seite an,
      // ist DAS der gespeicherte Stand — sonst gälte die Karte sofort als geändert.
      this.dirty.markClean('getraenke');
    }, { allowSignalWrites: true });

    this.tenantSettings.load().subscribe(s => {
      // defaultDuration/autoExpire/cleanupOn/cleanupMinutes bewusst NUR hier beim
      // initialen Laden setzen — NICHT (mehr) reaktiv per effect() auf
      // timing.settings(). Grund: Alle drei Karten (Dauer/Auto-Expire/Clean-up)
      // teilen sich EIN gemeinsames Settings-Objekt im ReservationTimingService.
      // Ein effect(), der bei JEDER Änderung von timing.settings() alle vier
      // Felder neu setzt, hätte auch nach dem Speichern einer EINZELNEN Karte
      // (z.B. Clean-up) ausgelöst — und dabei ungespeicherte Änderungen in den
      // ANDEREN Karten (z.B. eine gerade eingegebene, noch nicht gespeicherte
      // Standarddauer) stillschweigend mit dem zuletzt gespeicherten
      // Backend-Wert überschrieben. Ein einmaliger Sync beim Laden reicht aus,
      // da jede Karte ihre eigenen Änderungen ohnehin lokal sofort im Feld hält.
      const rt = { ...DEFAULT_RESERVATION_TIMING, ...(s.reservationTiming ?? {}) };
      this.defaultDuration.set(rt.defaultDurationMinutes);
      this.autoExpire.set(rt.autoExpireEnabled);
      this.cleanupOn.set(rt.cleanupEnabled);
      this.cleanupMinutes.set(rt.cleanupMinutes);

      this.noShowThreshold.set(s.noShowAutoBlockThreshold ?? null);
      this.autoCheckout.set(s.autoCheckoutEnabled ?? false);
      // Ohne diese beiden Zeilen blieb die VIP-Schwelle beim Direktaufruf dieser
      // Seite (ohne vorher geladenen tenantSettings.snapshot) fälschlich auf dem
      // Default (5) stehen — ein Speichern hätte dann den echten gespeicherten
      // Wert stillschweigend überschrieben.
      const vip = s.vipThreshold ?? 5;
      this.vipThreshold.set(vip);
      this.vipThresholdInput = vip;

      const wb = s.guestWinbackSettings;
      this.winbackEnabled.set(wb?.enabled ?? false);
      this.winbackInactiveWeeks.set(wb?.inactiveWeeks ?? 8);
      this.winbackCooldownWeeks.set(wb?.cooldownWeeks ?? 8);
      this.winbackMessage = s.emailSettings?.content?.['guest_winback']?.footerText ?? '';

      // Getränke bewusst ausgenommen — deren Baseline setzt der effect() oben.
      this.dirty.markClean('duration', 'autoExpire', 'cleanup', 'vip', 'winback', 'noShow', 'autoCheckout');
    });
  }

  readonly getraenkePresets = [1, 10, 20, 30, 40, 50, 60, 70, 80, 90, 100, 110, 120];

  toggleGetraenke(): void { this.getraenkeOn.update(v => !v); }
  setGetraenke(min: number): void { this.getraenkeMinutes.set(min); }

  // ── VIP-Schwelle ─────────────────────────────────────────────────────────────
  vipThreshold      = signal<number>(this.tenantSettings.snapshot?.vipThreshold ?? 5);
  vipThresholdInput = this.tenantSettings.snapshot?.vipThreshold ?? 5;
  savedVipThreshold = signal<boolean>(false);

  // Speichern-Feedback pro Card
  savedDuration   = signal<boolean>(false);
  savedAutoExpire = signal<boolean>(false);
  savedCleanup    = signal<boolean>(false);
  savedGetraenke  = signal<boolean>(false);

  // Praktische Presets, die Restaurants typischerweise verwenden.
  readonly durationPresets: DurationPreset[] = [
    { label: '60 min',  minutes: 60  },
    { label: '90 min',  minutes: 90  },
    { label: '2 Std.',  minutes: 120 },
    { label: '2,5 Std.', minutes: 150 },
    { label: '3 Std.',  minutes: 180 },
  ];

  readonly cleanupPresets: DurationPreset[] = [
    { label: '10 min', minutes: 10 },
    { label: '15 min', minutes: 15 },
    { label: '20 min', minutes: 20 },
    { label: '30 min', minutes: 30 },
  ];

  // Anschauliche Berechnung: bei einer 19:00-Reservierung wäre das …
  readonly previewExample = computed(() => {
    const start = new Date(); start.setHours(19, 0, 0, 0);
    const endRes = new Date(start.getTime() + this.defaultDuration() * 60_000);
    const endSlot = new Date(endRes.getTime() + (this.cleanupOn() ? this.cleanupMinutes() : 0) * 60_000);
    const fmt = (d: Date) => `${String(d.getHours()).padStart(2,'0')}:${String(d.getMinutes()).padStart(2,'0')}`;
    return {
      start:    fmt(start),
      endRes:   fmt(endRes),
      endSlot:  fmt(endSlot),
    };
  });

  // ────────────────────────────────────────────────────────────────
  //  Aktionen
  // ────────────────────────────────────────────────────────────────
  /** Setzt + klemmt den Wert auf [15, 480] — für Presets, Blur und Speichern. */
  setDuration(min: number): void {
    if (min < 15) min = 15;
    if (min > 480) min = 480;
    this.defaultDuration.set(Math.round(min));
  }

  /** Setzt + klemmt den Wert auf [5, 120] — für Presets, Blur und Speichern. */
  setCleanup(min: number): void {
    if (min < 5) min = 5;
    if (min > 120) min = 120;
    this.cleanupMinutes.set(Math.round(min));
  }

  /**
   * Während des Tippens im "eigener Wert"-Feld bewusst NICHT klemmen (siehe
   * setDuration/setCleanup) — sonst wird jede Zwischen-Eingabe unter dem
   * Minimum sofort auf das Minimum hochgezogen und im Feld angezeigt. Beim
   * Eintippen von z.B. "20" (Minimum 15) würde das erste Zeichen "2" bereits
   * auf "15" springen, sodass die zweite Ziffer "0" an "15" statt an "2"
   * angehängt wird → "150" statt "20". Geklemmt wird erst beim Verlassen des
   * Feldes (onDurationBlur/onCleanupBlur) oder beim Speichern.
   */
  onDurationInput(value: number | null): void {
    if (value === null || Number.isNaN(value)) return;
    this.defaultDuration.set(value);
  }

  onDurationBlur(): void {
    this.setDuration(this.defaultDuration());
  }

  onCleanupInput(value: number | null): void {
    if (value === null || Number.isNaN(value)) return;
    this.cleanupMinutes.set(value);
  }

  onCleanupBlur(): void {
    this.setCleanup(this.cleanupMinutes());
  }

  toggleAutoExpire(): void { this.autoExpire.update(v => !v); }
  toggleCleanup():    void { this.cleanupOn.update(v => !v); }

  setNoShowThreshold(val: number | null): void {
    this.noShowThreshold.set(val);
  }

  saveNoShowThreshold(): void {
    this.tenantSettings.save({
      ...this.tenantSettings.snapshot,
      noShowAutoBlockThreshold: this.noShowThreshold(),
    }).subscribe();
    this.dirty.markClean('noShow');
    this.savedNoShowThreshold.set(true);
    setTimeout(() => this.savedNoShowThreshold.set(false), 2000);
  }

  resetDefaults(): void {
    this.defaultDuration.set(DEFAULT_RESERVATION_TIMING.defaultDurationMinutes);
    this.autoExpire.set(    DEFAULT_RESERVATION_TIMING.autoExpireEnabled);
    this.cleanupOn.set(     DEFAULT_RESERVATION_TIMING.cleanupEnabled);
    this.cleanupMinutes.set(DEFAULT_RESERVATION_TIMING.cleanupMinutes);

    this.getraenkeOn.set(     DEFAULT_GETRAENKE_SETTINGS.enabled);
    this.getraenkeMinutes.set(DEFAULT_GETRAENKE_SETTINGS.minutes);

    this.vipThreshold.set(5);
    this.vipThresholdInput = 5;

    this.noShowThreshold.set(null);
    this.autoCheckout.set(false);

    this.winbackEnabled.set(false);
    this.winbackInactiveWeeks.set(8);
    this.winbackCooldownWeeks.set(8);
    this.winbackMessage = '';
  }

  saveDuration(): void {
    this.setDuration(this.defaultDuration());
    this.timing.save({ defaultDurationMinutes: this.defaultDuration() });
    this.dirty.markClean('duration');
    this.savedDuration.set(true);
    setTimeout(() => this.savedDuration.set(false), 2000);
  }

  saveAutoExpire(): void {
    this.timing.save({ autoExpireEnabled: this.autoExpire() });
    this.dirty.markClean('autoExpire');
    this.savedAutoExpire.set(true);
    setTimeout(() => this.savedAutoExpire.set(false), 2000);
  }

  saveCleanup(): void {
    this.setCleanup(this.cleanupMinutes());
    this.timing.save({ cleanupEnabled: this.cleanupOn(), cleanupMinutes: this.cleanupMinutes() });
    this.dirty.markClean('cleanup');
    this.savedCleanup.set(true);
    setTimeout(() => this.savedCleanup.set(false), 2000);
  }

  saveGetraenke(): void {
    this.getraenke.saveSettings({ enabled: this.getraenkeOn(), minutes: this.getraenkeMinutes() });
    this.dirty.markClean('getraenke');
    this.savedGetraenke.set(true);
    setTimeout(() => this.savedGetraenke.set(false), 2000);
  }

  toggleAutoCheckout(): void { this.autoCheckout.update(v => !v); }

  saveAutoCheckout(): void {
    this.tenantSettings.save({
      ...this.tenantSettings.snapshot,
      autoCheckoutEnabled: this.autoCheckout(),
    }).subscribe();
    this.dirty.markClean('autoCheckout');
    this.savedAutoCheckout.set(true);
    setTimeout(() => this.savedAutoCheckout.set(false), 2000);
  }

  saveVipThreshold(): void {
    const t = Math.max(1, Math.min(100, this.vipThresholdInput));
    this.vipThreshold.set(t);
    this.vipThresholdInput = t;
    this.tenantSettings.save({ ...this.tenantSettings.snapshot, vipThreshold: t }).subscribe();
    this.dirty.markClean('vip');
    this.savedVipThreshold.set(true);
    setTimeout(() => this.savedVipThreshold.set(false), 2000);
  }

  toggleWinback(): void { this.winbackEnabled.update(v => !v); }
  setWinbackInactiveWeeks(n: number): void { this.winbackInactiveWeeks.set(Math.max(1, Math.min(52, n))); }
  setWinbackCooldownWeeks(n: number): void { this.winbackCooldownWeeks.set(Math.max(1, Math.min(52, n))); }

  saveWinback(): void {
    const snapshot = this.tenantSettings.snapshot;

    // emailSettings.content wird von der "E-Mails"-Seite beim Speichern komplett
    // überschrieben (kein Deep-Merge dort) — hier daher selbst sauber mergen,
    // damit der Text für confirmation/reminder/cancel/no_show/guest_review
    // nicht durch das Speichern dieser Karte verloren geht.
    const email = snapshot.emailSettings ?? {};
    const content = { ...(email.content ?? {}) };
    content['guest_winback'] = {
      footerText: this.winbackMessage,
      infoText:   '',
      signature:  content['guest_winback']?.signature ?? 'Mit freundlichen Grüßen,\nIhr Restaurantteam',
    };

    this.tenantSettings.save({
      ...snapshot,
      guestWinbackSettings: {
        enabled:       this.winbackEnabled(),
        inactiveWeeks: this.winbackInactiveWeeks(),
        cooldownWeeks: this.winbackCooldownWeeks(),
      },
      emailSettings: { ...email, content },
    }).subscribe();

    this.dirty.markClean('winback');
    this.savedWinback.set(true);
    setTimeout(() => this.savedWinback.set(false), 2000);
  }
}

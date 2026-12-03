import { Component, OnInit, AfterViewInit, AfterViewChecked, OnDestroy, inject, signal, computed, ElementRef, ViewChild, HostListener } from '@angular/core';
import { NgClass, DecimalPipe, NgTemplateOutlet } from '@angular/common';
import { MatIconModule } from '@angular/material/icon';
import { RouterLink } from '@angular/router';
import { Subscription, interval, forkJoin, of, Observable } from 'rxjs';
import { switchMap, catchError, tap } from 'rxjs/operators';
import { TranslateModule } from '@ngx-translate/core';
import { DashboardService, DashboardStats } from '../../services/dashboard.service';
import { ReservationsService } from '../../services/reservations.service';
import { Reservation, ReservationStatus, STATUS_LABELS } from '../../services/reservation.types';
import { GuestsService, Guest } from '../../services/guests.service';
import { ReminderService } from '../../services/reminder.service';
import { RoomsService } from '../../services/rooms.service';
import { Announcement, AnnouncementCategory, AnnouncementsService } from '../../services/announcements.service';
import { OnboardingService, OnboardingStatus, OnboardingStepKey } from '../../services/onboarding.service';

const REFRESH_INTERVAL_MS = 60_000; // 60 Sekunden

@Component({
  selector: 'app-dashboard',
  standalone: true,
  imports: [MatIconModule, RouterLink, NgClass, NgTemplateOutlet, TranslateModule, DecimalPipe],
  templateUrl: './dashboard.component.html',
  styleUrl: './dashboard.component.scss',
})
export class DashboardComponent implements OnInit, AfterViewInit, AfterViewChecked, OnDestroy {
  private readonly svc         = inject(DashboardService);
  private readonly resSvc      = inject(ReservationsService);
  private readonly guestsSvc   = inject(GuestsService);
  private readonly reminderSvc = inject(ReminderService);
  private readonly roomsSvc    = inject(RoomsService);
  private readonly announcementsSvc = inject(AnnouncementsService);
  private readonly onboardingSvc    = inject(OnboardingService);

  // ── Einrichtungs-Checkliste (neue Kunden) ────────────────────────────────
  // Haken kommen automatisch aus den Daten (Backend: OnboardingStatusHandler).
  readonly onboarding = signal<OnboardingStatus | null>(null);
  readonly onboardingBusy = signal(false);
  /**
   * Sichtbar, solange nicht ausgeblendet. Komplett eingerichtete Kunden sehen sie nur,
   * wenn sie die Liste vorher unvollständig gesehen haben (Glückwunsch nach dem letzten
   * Schritt) — bestehende Kunden bekommen nach dem Update also keine Karte.
   */
  readonly showOnboarding = computed(() => {
    const o = this.onboarding();
    return !!o && !o.dismissed && (!o.complete || o.seenIncomplete);
  });
  /** Erster offener Schritt — bekommt den hervorgehobenen Button. */
  readonly nextOnboardingStep = computed(() => this.onboarding()?.steps.find(s => !s.done)?.key ?? null);

  readonly onboardingMeta: Record<OnboardingStepKey, { icon: string; route: string }> = {
    opening_hours:     { icon: 'schedule',          route: '/einstellungen/oeffnungszeiten' },
    rooms_tables:      { icon: 'table_restaurant',  route: '/restaurant-plan' },
    widget_design:     { icon: 'palette',           route: '/einstellungen/widget' },
    widget_embedded:   { icon: 'code',              route: '/einstellungen/widget' },
    first_reservation: { icon: 'event_available',   route: '/restaurant-plan' },
  };

  private loadOnboarding(): void {
    this.onboardingSvc.load().subscribe(s => this.onboarding.set(s));
  }

  /** Checkliste ausblenden (dauerhaft für dieses Restaurant). */
  dismissOnboarding(): void {
    this.updateOnboarding({ dismissed: true });
  }

  /** "Widget ist schon eingebunden" — ohne bisherige Online-Buchung nicht automatisch erkennbar. */
  confirmWidgetEmbedded(): void {
    this.updateOnboarding({ widgetEmbedded: true });
  }

  private updateOnboarding(patch: { dismissed?: boolean; widgetEmbedded?: boolean }): void {
    this.onboardingBusy.set(true);
    this.onboardingSvc.update(patch).subscribe({
      next:  s => { this.onboarding.set(s); this.onboardingBusy.set(false); },
      error: () => this.onboardingBusy.set(false),
    });
  }

  // ── What's new (Neuigkeiten der Plattform, gepflegt im Superadmin) ────────
  readonly announcements = signal<Announcement[]>([]);
  /** Großansicht eines Neuigkeiten-Bilds (Lightbox). */
  readonly lightboxImage = signal<string | null>(null);

  /**
   * Archiv-Modal ("Alle Neuigkeiten"): auch bereits gelesene Einträge nachlesen.
   * null = noch nicht geladen (Spinner), [] = es gibt keine Neuigkeiten.
   */
  readonly newsArchiveOpen = signal(false);
  readonly newsArchive = signal<Announcement[] | null>(null);
  readonly newsArchiveError = signal(false);

  /** Megafon-Button im Seitenkopf — Ziel der "Gelesen"-Flug-Animation. */
  @ViewChild('newsBtn') private newsBtnRef?: ElementRef<HTMLElement>;
  /** Karten, die gerade zum Button fliegen — schützt vor Doppelklick während der Animation. */
  private readonly flyingAnnouncements = new Set<string>();

  /** Aufgeklappte lange Texte (ID). */
  readonly expandedAnnouncements = signal<Set<string>>(new Set());

  readonly announcementMeta: Record<AnnouncementCategory, { label: string; icon: string }> = {
    feature:     { label: 'Neue Funktion', icon: 'auto_awesome' },
    improvement: { label: 'Verbesserung',  icon: 'trending_up' },
    info:        { label: 'Hinweis',       icon: 'info' },
  };

  /** Typsicherer Zugriff aus dem ng-template (dessen Kontext ist untypisiert). */
  newsMeta(a: Announcement): { label: string; icon: string } {
    return this.announcementMeta[a.category] ?? this.announcementMeta.info;
  }

  private loadAnnouncements(): void {
    this.announcementsSvc.list().subscribe(list => this.announcements.set(list));
  }

  /**
   * Optimistisch ausblenden; bei Fehler kommt der Eintrag beim nächsten Laden wieder.
   * Funktioniert aus Dashboard und Archiv — im Archiv bleibt der Eintrag stehen
   * und wechselt nur auf "gelesen".
   */
  dismissAnnouncement(id: string, card: HTMLElement | null = null): void {
    if (this.flyingAnnouncements.has(id)) return;
    this.setArchiveRead(id, true);

    // Im Dashboard fliegt die Karte erst in den Megafon-Button ("hier findest du
    // sie wieder") und wird danach aus der Liste entfernt. Im Archiv bleibt sie
    // stehen und wechselt nur den Status → dort kein card-Element übergeben.
    const removeFromList = () => this.announcements.update(list => list.filter(a => a.id !== id));
    if (card) {
      this.flyingAnnouncements.add(id);
      this.flyCardToNewsButton(card).finally(() => {
        this.flyingAnnouncements.delete(id);
        removeFromList();
      });
    } else {
      removeFromList();
    }

    this.announcementsSvc.dismiss(id).subscribe({
      error: () => { this.setArchiveRead(id, false); this.loadAnnouncements(); },
    });
  }

  /** "Als ungelesen markieren": Eintrag kommt zurück in den Dashboard-Bereich. */
  markAnnouncementUnread(id: string): void {
    this.setArchiveRead(id, false);
    this.announcementsSvc.undismiss(id).subscribe({
      next:  () => this.loadAnnouncements(),
      error: () => this.setArchiveRead(id, true),
    });
  }

  /**
   * Fliegt eine Kopie der Karte verkleinert in den Megafon-Button; die Original-Karte
   * klappt parallel zusammen, damit die Liste darunter ruhig nachrückt.
   * Ohne Ziel-Button oder bei "Bewegung reduzieren" (Betriebssystem) sofort fertig.
   */
  private async flyCardToNewsButton(card: HTMLElement): Promise<void> {
    const target = this.newsBtnRef?.nativeElement;
    const reduceMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
    if (!target || reduceMotion || typeof card.animate !== 'function') return;

    const from = card.getBoundingClientRect();
    const to   = target.getBoundingClientRect();

    // Kopie behält die _ngcontent-Attribute → die Komponenten-Styles greifen weiter,
    // solange sie im DOM der Komponente hängt (nicht in document.body).
    const ghost = card.cloneNode(true) as HTMLElement;
    ghost.classList.add('news-card--ghost');
    Object.assign(ghost.style, {
      position: 'fixed', left: `${from.left}px`, top: `${from.top}px`,
      width: `${from.width}px`, height: `${from.height}px`, margin: '0',
    });
    card.parentElement!.appendChild(ghost);

    const dx    = to.left + to.width / 2 - (from.left + from.width / 2);
    const dy    = to.top + to.height / 2 - (from.top + from.height / 2);
    const scale = Math.max(0.04, Math.min(to.width / from.width, to.height / from.height));

    const fly = ghost.animate([
      { transform: 'translate(0, 0) scale(1)', opacity: 1, borderRadius: '12px' },
      { transform: `translate(${dx * 0.35}px, ${dy * 0.15}px) scale(.6)`, opacity: .9, offset: .35 },
      { transform: `translate(${dx}px, ${dy}px) scale(${scale})`, opacity: .15, borderRadius: '50%' },
    ], { duration: 650, easing: 'cubic-bezier(.55, 0, .3, 1)', fill: 'forwards' });

    // Original sofort unsichtbar, dann zusammenklappen (Platz wird frei).
    card.style.overflow = 'hidden';
    const collapse = card.animate([
      { opacity: 0, height: `${from.height}px` },
      { opacity: 0, height: '0px', paddingTop: '0', paddingBottom: '0', borderWidth: '0', marginBottom: '-10px' },
    ], { duration: 380, delay: 200, easing: 'ease-in-out', fill: 'forwards' });

    try {
      await Promise.all([fly.finished, collapse.finished]);
    } catch { /* abgebrochen (z. B. Navigation) — trotzdem aufräumen */ }
    ghost.remove();

    // Kleiner "Plopp" am Button: Eintrag ist angekommen.
    target.animate([
      { transform: 'scale(1)' }, { transform: 'scale(1.22)' }, { transform: 'scale(.94)' }, { transform: 'scale(1)' },
    ], { duration: 420, easing: 'ease-out' });
  }

  openNewsArchive(): void {
    this.newsArchiveOpen.set(true);
    this.newsArchive.set(null);
    this.newsArchiveError.set(false);
    this.announcementsSvc.archive().subscribe({
      next:  list => this.newsArchive.set(list),
      error: () => { this.newsArchive.set([]); this.newsArchiveError.set(true); },
    });
  }

  closeNewsArchive(): void {
    this.newsArchiveOpen.set(false);
  }

  private setArchiveRead(id: string, read: boolean): void {
    this.newsArchive.update(list => list?.map(a => a.id === id ? { ...a, read } : a) ?? null);
  }

  /** Escape schließt zuerst die Bild-Großansicht, dann das Archiv. */
  @HostListener('document:keydown.escape')
  onEscape(): void {
    if (this.lightboxImage()) {
      this.closeLightbox();
    } else if (this.newsArchiveOpen()) {
      this.closeNewsArchive();
    }
  }

  closeLightbox(): void {
    this.lightboxImage.set(null);
  }

  toggleAnnouncement(id: string): void {
    this.expandedAnnouncements.update(set => {
      const next = new Set(set);
      next.has(id) ? next.delete(id) : next.add(id);
      return next;
    });
  }

  /** Lange Texte zunächst gekürzt anzeigen ("Weiterlesen"). */
  isLongAnnouncement(a: Announcement): boolean {
    return a.body.length > 280 || a.body.split('\n').length > 4;
  }

  formatAnnouncementDate(iso: string | null): string {
    if (!iso) return '';
    return new Date(iso).toLocaleDateString('de-DE', { day: '2-digit', month: 'long', year: 'numeric' });
  }
  private refreshSub?: Subscription;

  /**
   * Referenz auf die linke Spalte, um deren gerenderte Höhe zu messen — die
   * rechte Spalte ("Heutige Reservierungen") soll exakt so hoch sein wie die
   * linke (bis "Vorschau" unten), nicht höher. Reines CSS (Grid
   * align-items: stretch) reicht dafür nicht: die Seite hat keine feste
   * Viewport-Höhe, daher würde die Auto-Zeilenhöhe des Grids sich einfach
   * nach dem höheren Inhalt richten (bei vielen Reservierungen also nach der
   * rechten Spalte) statt die rechte auf die linke zu begrenzen. Per
   * ResizeObserver wird die linke Höhe gemessen und als max-height an die
   * rechte Spalte gebunden; überschüssige Reservierungen scrollen dann
   * intern (siehe .res-compact-list).
   */
  @ViewChild('leftCol') private leftColRef?: ElementRef<HTMLElement>;
  readonly leftColHeight = signal<number | null>(null);
  private leftColObserver?: ResizeObserver;

  /** Fällige Erinnerungen — direkt vom Service (reaktiv) */
  readonly dueReminders = this.reminderSvc.due;

  readonly stats          = signal<DashboardStats | null>(null);
  readonly todayRes       = signal<Reservation[]>([]);
  readonly weekRes        = signal<Reservation[]>([]);
  readonly birthdayGuests = signal<Guest[]>([]);
  readonly weddingGuests  = signal<Guest[]>([]);
  readonly loading        = signal(true);
  readonly error         = signal(false);
  readonly lastUpdated   = signal<Date | null>(null);

  /**
   * Venue-ids, deren Tischplan (für die displayNumber-Auflösung) bereits
   * einmal nachgeladen wurde — verhindert wiederholtes Nachladen bei jedem
   * 60-Sekunden-Refresh.
   */
  private readonly loadedRoomLayoutIds = new Set<string>();

  /** Montag und Sonntag der aktuellen Woche als ISO-Strings */
  private readonly weekRange = (() => {
    const d = new Date();
    const day = d.getDay(); // 0=So, 1=Mo, ...
    const diffToMon = (day === 0 ? -6 : 1 - day);
    const mon = new Date(d); mon.setDate(d.getDate() + diffToMon);
    const sun = new Date(mon); sun.setDate(mon.getDate() + 6);
    const fmt = (dt: Date) => new Date(dt.getTime() - dt.getTimezoneOffset() * 60_000).toISOString().split('T')[0];
    return { from: fmt(mon), to: fmt(sun) };
  })();

  readonly today = new Date().toLocaleDateString('de-DE', {
    weekday: 'long', day: '2-digit', month: 'long', year: 'numeric',
  });

  private readonly todayIso = (() => {
    const d = new Date();
    return new Date(d.getTime() - d.getTimezoneOffset() * 60_000).toISOString().split('T')[0];
  })();

  /** Heutige Reservierungen chronologisch sortiert, aktive zuerst — alle außer cancelled/no_show */
  readonly upcomingRes = computed(() =>
    this.todayRes()
      .filter(r => r.status !== 'cancelled' && r.status !== 'no_show')
      .sort((a, b) => {
        const activeStatuses = ['seated', 'cleanup'];
        const aActive = activeStatuses.includes(a.status) ? 0 : 1;
        const bActive = activeStatuses.includes(b.status) ? 0 : 1;
        if (aActive !== bActive) return aActive - bActive;
        return new Date(a.starts_at).getTime() - new Date(b.starts_at).getTime();
      }),
  );

  /** Herkunfts-Aufschlüsselung der heutigen Reservierungen */
  readonly sourceBreakdown = computed(() => {
    const res = this.todayRes().filter(r => r.status !== 'cancelled');
    return {
      online:  res.filter(r => r.source === 'online').length,
      admin:   res.filter(r => r.source === 'admin' || !r.source).length,
      walk_in: res.filter(r => r.source === 'walk_in').length,
    };
  });

  /** Today-Stats direkt aus geladenen Reservierungen — konsistent mit der rechten Spalte */
  readonly todayStats = computed(() => {
    const res = this.todayRes();
    const active = res.filter(r => !['cancelled', 'no_show'].includes(r.status));
    const seated = res.filter(r => r.status === 'seated' || r.status === 'cleanup');
    return {
      total:         active.length,
      guests:        active.reduce((sum, r) => sum + (r.party_size ?? 0), 0),
      pending:       res.filter(r => r.status === 'pending').length,
      confirmed:     res.filter(r => r.status === 'confirmed').length,
      seated:        seated.length,
      seated_guests: seated.reduce((sum, r) => sum + (r.party_size ?? 0), 0),
      completed:     res.filter(r => r.status === 'completed').length,
      cancelled:     res.filter(r => r.status === 'cancelled').length,
      no_show:       res.filter(r => r.status === 'no_show').length,
    };
  });

  /** No-Show-Rate heute in % */
  readonly noShowRate = computed(() => {
    const t = this.todayStats();
    if (t.total === 0) return 0;
    return Math.round((t.no_show / t.total) * 100);
  });

  /** Gesamtkapazität aller Räume (Summe der Sitzplätze) */
  readonly totalCapacity = computed(() =>
    this.roomsSvc.rooms().reduce((sum, r) => sum + (r.seatCount ?? 0), 0)
  );

  /** Aktuell besetzte Plätze (seated + cleanup Reservierungen heute) */
  readonly occupiedSeats = computed(() => this.todayStats().seated_guests);

  /** Freie Plätze = Gesamtkapazität − besetzte Plätze */
  readonly freeSeats = computed(() => {
    const cap = this.totalCapacity();
    if (cap === 0) return null;
    return Math.max(0, cap - this.occupiedSeats());
  });

  /**
   * Auslastung in % = aktuell besetzte Plätze / Gesamtkapazität.
   * (Nicht "abgeschlossene + aktive Reservierungen / gesamt" — das wäre
   * eine Tages-Erledigungsquote und würde gegen Ende des Tages Richtung
   * 100% wandern, selbst wenn gerade niemand mehr im Restaurant sitzt.)
   */
  readonly utilizationRate = computed(() => {
    const cap = this.totalCapacity();
    if (cap === 0) return 0;
    return Math.round((this.occupiedSeats() / cap) * 100);
  });

  /**
   * Höchste gleichzeitige Gästezahl heute (Sweep-Line über die Zeiträume
   * starts_at → ends_at aller aktiven Reservierungen). Wichtig, weil ein
   * Restaurant mit z. B. 50 Plätzen und 3 Turns pro Tag locker 150 Gäste
   * insgesamt bedient — das ist aber niemals "150 gleichzeitig". Nur die
   * größte Überschneidung zählt für die Kapazitätsauslastung.
   */
  readonly peakConcurrentGuests = computed(() => {
    const active = this.todayRes().filter(r => !['cancelled', 'no_show'].includes(r.status));
    if (active.length === 0) return 0;

    const events: { time: number; delta: number }[] = [];
    for (const r of active) {
      const size  = r.party_size ?? 0;
      const start = new Date(r.starts_at).getTime();
      const end   = new Date(r.ends_at).getTime();
      if (!Number.isFinite(start) || !Number.isFinite(end) || end <= start || size <= 0) continue;
      events.push({ time: start, delta: size });
      events.push({ time: end, delta: -size });
    }

    // Bei identischem Zeitpunkt zuerst Abgänge, dann Zugänge verrechnen —
    // sonst zählt ein nahtloser Tischwechsel fälschlich als Überschneidung.
    events.sort((a, b) => a.time - b.time || a.delta - b.delta);

    let current = 0;
    let peak = 0;
    for (const ev of events) {
      current += ev.delta;
      if (current > peak) peak = current;
    }
    return peak;
  });

  /** Insight-Chips: stärkster Tag, Stoßzeit, Walk-ins, Auslastung, Pending, Ø-Gruppe */
  readonly insights = computed((): { icon: string; text: string; type: 'info' | 'warn' | 'success' }[] => {
    const result: { icon: string; text: string; type: 'info' | 'warn' | 'success' }[] = [];
    const res    = this.weekRes();
    const today  = this.todayRes();
    const ts     = this.todayStats();
    const src    = this.sourceBreakdown();
    const active = today.filter(r => !['cancelled', 'no_show'].includes(r.status));

    // ── 1. Stärkster Wochentag ────────────────────────────────────────────────
    if (res.length > 0) {
      const DAYS = ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'];
      const counts = new Array(7).fill(0);
      for (const r of res) counts[new Date(r.starts_at).getDay()]++;
      const maxCount = Math.max(...counts);
      if (maxCount > 0) {
        const peakDays  = DAYS.filter((_, i) => counts[i] === maxCount);
        const isToday   = counts[new Date().getDay()] === maxCount;
        const label     = isToday ? 'Heute' : peakDays.join(' & ');
        // Bei "Heute" die bereits geladene, autoritative Today-Zahl (ts.total,
        // identisch mit der Hero-Card) verwenden statt der separat aus weekRes
        // gebucketen Zahl — sonst können beide Werte durch Zeitzonen-Rundung
        // beim Wochentags-Bucketing minimal auseinanderlaufen.
        const displayCount = isToday ? active.length : maxCount;
        result.push({
          icon: 'trending_up',
          text: `${label} ist euer stärkster Tag dieser Woche — ${displayCount} Reservierungen`,
          type: 'success',
        });
      }
    }

    // ── 2. Kapazitäts-Auslastung (max. gleichzeitige Gäste / Gesamtsitzplätze) ──
    // Nicht die Summe aller Gäste des Tages verwenden — bei mehreren Turns
    // pro Tag würde das künstlich über 100% "ausgebucht" anzeigen, obwohl
    // nie alle Plätze gleichzeitig belegt waren.
    const cap  = this.totalCapacity();
    const peak = this.peakConcurrentGuests();
    if (cap > 0 && peak > 0) {
      const capUtil = Math.round((peak / cap) * 100);
      if (capUtil >= 75) {
        result.push({
          icon: 'local_fire_department',
          text: `Heute zu ${Math.min(capUtil, 100)}% ausgebucht — starker Tag!`,
          type: 'success',
        });
      }
    }

    // ── 3. Offene Bestätigungen ───────────────────────────────────────────────
    if (ts.pending >= 2) {
      result.push({
        icon: 'pending_actions',
        text: `${ts.pending} Reservierungen heute warten noch auf Bestätigung`,
        type: 'warn',
      });
    }

    // ── 5. Walk-ins ───────────────────────────────────────────────────────────
    if (src.walk_in >= 2 && ts.total > 0) {
      const pct = Math.round((src.walk_in / ts.total) * 100);
      result.push({
        icon: 'directions_walk',
        text: `${src.walk_in} Walk-ins heute — ${pct}% eurer Gäste sind spontan da`,
        type: 'info',
      });
    }

    // ── 6. Ø-Gruppengröße (nur wenn interessant ≥ 3 Personen) ────────────────
    if (active.length >= 3) {
      const avg = active.reduce((s, r) => s + (r.party_size ?? 0), 0) / active.length;
      if (avg >= 3) {
        result.push({
          icon: 'group',
          text: `Durchschnittliche Gruppe heute: ${avg.toFixed(1)} Personen`,
          type: 'info',
        });
      }
    }

    return result;
  });

  ngOnInit(): void {
    this.fetchAll(true);
    this.loadAnnouncements();
    this.loadOnboarding();

    // Automatisch alle 60 Sekunden aktualisieren
    this.refreshSub = interval(REFRESH_INTERVAL_MS)
      .pipe(switchMap(() => this.fetchAll$(false)))
      .subscribe();
  }

  ngAfterViewInit(): void {
    this.observeLeftColumn();
  }

  ngAfterViewChecked(): void {
    this.observeLeftColumn();
  }

  /**
   * Hängt den ResizeObserver an die linke Spalte — sobald sie im DOM ist.
   *
   * Wichtig: #leftCol liegt innerhalb von `@if (stats(); as s)`. Beim ersten
   * ngAfterViewInit sind die Stats in aller Regel noch nicht geladen, die
   * ViewChild-Referenz ist also leer und der Observer wurde nie gesetzt —
   * damit blieb leftColHeight für immer null und die Höhenkopplung der
   * rechten Spalte war faktisch wirkungslos. Deshalb wird bei jedem
   * View-Check erneut geprüft; der Guard auf leftColObserver sorgt dafür,
   * dass genau einmal beobachtet wird.
   */
  private observeLeftColumn(): void {
    const el = this.leftColRef?.nativeElement;
    if (!el || this.leftColObserver) return;
    this.leftColObserver = new ResizeObserver(entries => {
      const h = entries[0]?.contentRect.height;
      if (h) this.leftColHeight.set(Math.round(h));
    });
    this.leftColObserver.observe(el);
  }

  ngOnDestroy(): void {
    this.refreshSub?.unsubscribe();
    this.leftColObserver?.disconnect();
  }

  refresh(): void {
    this.fetchAll(false);
    this.loadAnnouncements();
    this.loadOnboarding();
  }

  /** Beide Quellen gleichzeitig laden */
  private fetchAll(showLoading: boolean): void {
    if (showLoading) this.loading.set(true);
    this.error.set(false);

    const todayMmDd = this.todayIso.slice(5); // 'MM-DD'

    forkJoin({
      stats:   this.svc.load(),
      res:     this.resSvc.load({ date: this.todayIso, limit: 200 }),
      weekRes: this.resSvc.load({ dateFrom: this.weekRange.from, dateTo: this.weekRange.to, limit: 1000 }),
      guests:  this.guestsSvc.load({ limit: 500 }),
    }).subscribe({
      next: ({ stats, res, weekRes, guests }) => {
        this.stats.set(stats);
        this.todayRes.set(res.reservations);
        this.weekRes.set(weekRes.reservations.filter(r => r.status !== 'cancelled' && r.status !== 'no_show'));
        this.birthdayGuests.set(
          guests.guests.filter(g => g.birthday?.slice(5) === todayMmDd)
        );
        this.weddingGuests.set(
          guests.guests.filter(g => g.wedding_date?.slice(5) === todayMmDd)
        );
        this.loading.set(false);
        this.lastUpdated.set(new Date());

        // Tischpläne der betroffenen Räume im Hintergrund nachladen, damit
        // statt der rohen technischen Tisch-id die vom Betreiber vergebene
        // Anzeigenummer (displayNumber) gezeigt werden kann. Blockiert das
        // Dashboard-Loading nicht — die Liste zeigt zunächst die id und
        // aktualisiert sich automatisch (Signal), sobald der Tischplan da ist.
        const venueIds = [...new Set(
          res.reservations.filter(r => r.table_number != null).map(r => r.venue_id),
        )];
        this.ensureRoomLayouts(venueIds).subscribe();
      },
      error: () => {
        this.error.set(true);
        this.loading.set(false);
      },
    });
  }

  /** Lädt den Tischplan jedes noch nicht gecachten Raums nach (parallel). */
  private ensureRoomLayouts(venueIds: string[]): Observable<unknown> {
    const toLoad = venueIds.filter(id => !this.loadedRoomLayoutIds.has(id));
    if (toLoad.length === 0) return of(null);
    return forkJoin(
      toLoad.map(id =>
        this.roomsSvc.loadRoomLayout(id).pipe(
          tap(() => this.loadedRoomLayoutIds.add(id)),
          catchError(() => of(null)),
        ),
      ),
    );
  }

  /**
   * Anzeigenummer für den Tisch einer Reservierung — löst `table_number`
   * (rohe technische id) über den (ggf. nachgeladenen) Tischplan des
   * jeweiligen Raums zur vom Betreiber vergebenen Nummer auf. Fallback: die
   * rohe id, solange der Tischplan noch lädt oder keine eigene Nummer gesetzt
   * ist.
   */
  getTableDisplay(r: Reservation): string {
    if (r.table_number === null || r.table_number === undefined) return '';
    const table = this.roomsSvc.getRoom(r.venue_id)?.tables?.find(t => t.id === r.table_number);
    const custom = table?.displayNumber?.trim();
    return custom ? custom : String(r.table_number);
  }

  private fetchAll$(showLoading: boolean) {
    this.fetchAll(showLoading);
    // interval braucht ein Observable zurück — wir nutzen es nur für den Side-Effect
    return [];
  }

  dismissReminder(id: string): void {
    this.reminderSvc.remove(id);
  }

  formatReminderDate(iso: string): string {
    const [y, m, d] = iso.split('-');
    return `${d}.${m}.${y}`;
  }

  formatTime(iso: string): string {
    return new Date(iso).toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' });
  }

  formatUpdated(d: Date): string {
    return d.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
  }

  statusLabel(s: ReservationStatus): string {
    return STATUS_LABELS[s] ?? s;
  }

  statusClass(s: ReservationStatus): string {
    const map: Record<string, string> = {
      pending:   'badge--warn',
      confirmed: 'badge--primary',
      seated:    'badge--active',
      cleanup:   'badge--cleanup',
      completed: 'badge--muted',
      cancelled: 'badge--danger',
      no_show:   'badge--danger',
    };
    return map[s] ?? '';
  }

  /** Initialen aus Gastname (max. 2 Zeichen) */
  initials(name: string): string {
    const parts = name.trim().split(/\s+/);
    if (parts.length >= 2) return (parts[0][0] + parts[1][0]).toUpperCase();
    return name.slice(0, 2).toUpperCase();
  }

  /** CSS-Klasse für den farbigen Akzentstreifen links */
  rowAccentClass(s: ReservationStatus): string {
    const map: Record<string, string> = {
      pending:   'accent--warn',
      confirmed: 'accent--primary',
      seated:    'accent--active',
      cleanup:   'accent--cleanup',
      completed: 'accent--muted',
      cancelled: 'accent--danger',
      no_show:   'accent--danger',
    };
    return map[s] ?? '';
  }
}

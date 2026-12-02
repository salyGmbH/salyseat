import { Injectable, inject, signal, computed, OnDestroy } from '@angular/core';
import { NotizenService, Notiz } from './notizen.service';
import { PlanService } from './plan.service';
import { localDateIso } from '../shared/local-date.util';

@Injectable({ providedIn: 'root' })
export class NotizenStateService implements OnDestroy {
  private readonly svc = inject(NotizenService);
  private readonly plan = inject(PlanService);

  // Tagesdatum als Signal statt als Konstante: das Admin-Panel läuft im
  // Restaurantbetrieb regelmäßig über Mitternacht durch. Als einmalig
  // berechnetes Feld zeigte das Badge danach bis zum nächsten Reload die
  // Notizen des Vortags. Der Uhr-Timer unten zieht es mit.
  private readonly _today = signal(localDateIso());
  readonly today = this._today.asReadonly();

  // ── Aktuelle Uhrzeit (alle 30 Sek aktualisiert) ───────────────────────────
  private nowTime = signal(this.currentHHMM());
  private readonly clockTimer = setInterval(() => {
    this.nowTime.set(this.currentHHMM());

    const heute = localDateIso();
    if (heute !== this._today()) {
      this._today.set(heute);
      this.load();   // beim Tageswechsel den Stand des neuen Tages holen
    }
  }, 30_000);

  // ── Notizen des laufenden Fensters ────────────────────────────────────────
  // Geladen wird heute UND morgen, gefiltert wird im Frontend auf `_today()`.
  // Beides hat einen Grund: der Server liefert nicht mehr den kompletten
  // Bestand des Tenants (nach einem Betriebsjahr vierstellig, für eine
  // Handvoll Einträge), und der zusätzliche Tag deckt den Sprung über
  // Mitternacht ab — sonst stünde das Panel zwischen Tageswechsel und
  // Rückkehr des Requests kurz leer da.
  private allNotes = signal<Notiz[]>([]);

  // Ganztagsnotizen stehen hier bewusst VORN ('00:00'), auf der Notizenseite
  // dagegen am Ende des Tages ('99:99'). Das ist kein Versehen: dieses Panel
  // listet nur fällige Notizen des laufenden Tages, und eine Notiz ohne
  // Uhrzeit ist seit Tagesbeginn fällig. Die Seite zeigt ganze Wochen oder
  // Monate untereinander — dort gehört eine Notiz ohne Uhrzeit hinter die
  // terminierten desselben Tages.
  private allTodayNotes = computed(() =>
    this.allNotes()
      .filter(n => n.date === this._today())
      .sort((a, b) => (a.time ?? '00:00').localeCompare(b.time ?? '00:00'))
  );

  // ── Zeitlich fällige Notizen ──────────────────────────────────────────────
  todayNotes = computed(() => {
    const now = this.nowTime();
    return this.allTodayNotes().filter(n => !n.time || n.time <= now);
  });

  // ── Abgeleitete Zustände ──────────────────────────────────────────────────
  // "Offen" = fällig + nicht erledigt. Das ist genau die Menge, die das
  // Notizen-Panel auflistet — Badge, Sidebar-Button und Panel müssen sich auf
  // dieselbe Zahl beziehen, sonst steht am Button eine 4, während das Panel
  // leer ist.
  unreadToday = computed(() => this.todayNotes().filter(n => !n.done));
  openCount   = computed(() => this.unreadToday().length);
  hasUnread   = computed(() => this.openCount() > 0);

  // Panel-Sichtbarkeit & Float-Status
  panelOpen      = signal(false);
  floatDismissed = signal(sessionStorage.getItem('nf-dismissed') === '1');

  // ── Änderungszähler ───────────────────────────────────────────────────────
  // Das Float-Panel hängt im Admin-Layout und ist damit auch auf der
  // Notizenseite selbst sichtbar. Beide halten aber ihre eigene Liste — die
  // Seite braucht auch andere Tage, das Panel nur den heutigen. Ohne ein
  // gemeinsames Signal blieben die Karten der Seite auf "offen" stehen,
  // nachdem im Panel "Alle gelesen" geklickt wurde; auffallen würde der
  // Unterschied erst beim nächsten Reload.
  private readonly _revision = signal(0);
  readonly revision = this._revision.asReadonly();

  /** Wie `load()`, sagt aber zusätzlich allen anderen Ansichten Bescheid.
   *  Vom Float-Panel nach jeder Änderung aufzurufen — die Notizenseite lädt
   *  ihren eigenen Zeitraum daraufhin still nach. */
  notifyChanged(): void {
    this.load();
    this._revision.update(v => v + 1);
  }

  constructor() { this.load(); }

  ngOnDestroy(): void { clearInterval(this.clockTimer); }

  /** Laufende Nummer der jüngsten Anfrage. notifyChanged() feuert nach jeder
   *  Änderung ein load(), und "Alle gelesen" löst bei mehreren Notizen mehrere
   *  davon kurz hintereinander aus. Antworten kommen nicht zwingend in der
   *  Reihenfolge zurück, in der sie losgeschickt wurden — ohne diesen Zähler
   *  konnte eine ältere Antwort die neuere überschreiben und das Badge stand
   *  wieder auf dem Stand von vor dem Klick. */
  private loadToken = 0;

  load(): void {
    // Notizen sind ab Plan Menü enthalten; der Server antwortet sonst mit 403. Im Plan
    // Tisch gar nicht erst anfragen (sonst bei jedem Seitenaufruf ein Fehler im Netzwerk-Tab).
    if (!this.plan.can('notizen')) return;

    const heute = this._today();
    const token = ++this.loadToken;

    this.svc.getAll(heute, this.tomorrowOf(heute)).subscribe({
      next: all => {
        if (token !== this.loadToken) return;   // überholte Antwort verwerfen
        this.allNotes.set(all);
      },
      // Schlägt das Laden fehl, bleibt der letzte bekannte Stand stehen. Ein
      // stiller Fehler ist hier vertretbar: Badge und Panel sind eine
      // Nebeninformation, für die kein Dialog aufpoppen soll. Ohne Handler
      // würde RxJS den Fehler dagegen als unhandled in die Konsole werfen.
      error: () => {},
    });
  }

  togglePanel(): void {
    this.dismiss();
    this.panelOpen.update(v => !v);
  }

  dismiss(): void {
    this.floatDismissed.set(true);
    sessionStorage.setItem('nf-dismissed', '1');
  }

  closePanel(): void { this.panelOpen.set(false); }

  /** Der Folgetag zu "YYYY-MM-DD". Über den Date-Konstruktor statt per
   *  String-Arithmetik, damit Monatswechsel und Schaltjahre von selbst
   *  stimmen — der 31.12. ergibt so den 1.1. des Folgejahres. */
  private tomorrowOf(date: string): string {
    const [y, m, d] = date.split('-').map(Number);

    return localDateIso(new Date(y, m - 1, d + 1));
  }

  private currentHHMM(): string {
    const d = new Date();
    return `${String(d.getHours()).padStart(2,'0')}:${String(d.getMinutes()).padStart(2,'0')}`;
  }
}

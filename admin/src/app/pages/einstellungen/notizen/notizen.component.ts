import {
  Component, inject, signal, computed, effect, untracked,
  OnInit, OnDestroy, HostListener
} from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { MatIconModule } from '@angular/material/icon';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import {
  NotizenService, Notiz, CreateNotizDto, NotizCreatedBy
} from '../../../services/notizen.service';
import { NotizenStateService } from '../../../services/notizen-state.service';
import { localDateIso } from '../../../shared/local-date.util';

type ColorKey = Notiz['color'];
// 'day' ist kein Knopf im Segment-Toggle, sondern der Zustand nach einem Klick
// in den Kalender: gefiltert wird dann auf `selected()`.
type RangeFilter = 'all' | 'today' | 'week' | 'month' | 'day';

/** Die Chips unter dem Zeitraum-Filter. Zwei Gruppen, die unabhängig
 *  voneinander wirken: der Erledigt-Status und die Farb-Kategorie. */
type DoneKey  = 'open' | 'done';
type ChipKey  = DoneKey | ColorKey;

/** Eine Zelle im Monatskalender links. Zellen vor dem Monatsersten sind
 *  Platzhalter (`cur: false`) und tragen weder Punkt noch Markierung. */
interface CalCell {
  date: string;
  day: number;
  cur: boolean;
  hasMark: boolean;
  overdue: boolean;
}

interface FormState {
  date: string;
  time: string;
  allDay: boolean;
  title: string;
  text: string;
  color: ColorKey;
}

// Montagsbasiert wie der Kalender selbst. Die Beschriftungen kommen aus dem
// bereits vorhandenen `common.days_short` — eigene Notizen-Keys wären eine
// zweite Stelle, an der dieselben sieben Wörter gepflegt werden müssten.
const WEEKDAY_KEYS = [
  'common.days_short.mon', 'common.days_short.tue', 'common.days_short.wed',
  'common.days_short.thu', 'common.days_short.fri', 'common.days_short.sat',
  'common.days_short.sun',
];

@Component({
  selector: 'app-notizen',
  standalone: true,
  imports: [CommonModule, FormsModule, MatIconModule, TranslateModule],
  templateUrl: './notizen.component.html',
  styleUrl:    './notizen.component.scss',
})
export class NotizenComponent implements OnInit, OnDestroy {
  private readonly svc = inject(NotizenService);
  private readonly notizenState = inject(NotizenStateService);
  private readonly translate = inject(TranslateService);

  // ── Daten ──────────────────────────────────────────────────────────────────
  // `notizen` enthält nur noch den aktiven Zeitraum, nicht mehr den gesamten
  // Bestand des Tenants: bei jahrelangem Betrieb kamen sonst mit jedem
  // Seitenaufruf tausende Notizen über die Leitung, um ein Dutzend anzuzeigen.
  notizen   = signal<Notiz[]>([]);
  loading   = signal(false);
  saving    = signal(false);
  saved     = signal(false);

  /** Alle Tage mit mindestens einer Notiz — für die Punkte im Kalender, der
   *  ja auch Monate außerhalb des geladenen Zeitraums zeigt. Kommt vom
   *  schlanken /notizen/dates und ist damit der einzige Aufruf, der noch den
   *  vollen Bestand berührt: reine Datums-Strings, pro Tag genau einer. */
  private readonly markedDates = signal<ReadonlySet<string>>(new Set());

  /** Teilmenge von `markedDates`: Tage mit mindestens einer unerledigten
   *  Notiz. Vergangene Tage daraus färbt der Kalender rot — im Servicebetrieb
   *  rutscht sonst leicht eine Notiz durch, die auf einen Tag vor dem gerade
   *  angezeigten Zeitraum datiert war. */
  private readonly openDates = signal<ReadonlySet<string>>(new Set());

  /** Sind die Kalenderdaten schon da? Liste und Daten kommen aus zwei
   *  unabhängigen Requests, und die Leer-Meldung unterscheidet anhand der
   *  Daten zwischen "nichts im Filter" und "noch gar nichts angelegt".
   *  Antwortet die Liste zuerst, stand ohne dieses Signal kurz die falsche
   *  der beiden Meldungen da und sprang dann um. */
  datesLoaded = signal(false);

  // Fehlermeldung über der Liste — wie in der Reservierungsliste. Vorher hatten
  // Löschen, Erledigt-Umschalten und das Laden gar keinen error-Handler: schlug
  // ein Request fehl, blieb die Oberfläche einfach stehen, ohne Hinweis.
  actionError = signal<string | null>(null);

  // ── Info-Box im Seitenkopf ────────────────────────────────────────────────
  // Standardmäßig zu: der Hinweis richtet sich an neue Nutzer, für alle anderen
  // wäre er nur eine Zeile, die jedes Mal weggescrollt werden muss.
  infoHeader = signal(false);

  // ── Haupt-Kalender (linke Spalte) ─────────────────────────────────────────
  calYear   = signal(new Date().getFullYear());
  calMonth  = signal(new Date().getMonth());   // 0-based
  selected  = signal<string>(localDateIso());  // "YYYY-MM-DD"

  // ── Date-Picker (Formular-Dropdown) ───────────────────────────────────────
  dpOpen    = signal(false);
  dpYear    = signal(new Date().getFullYear());
  dpMonth   = signal(new Date().getMonth());

  // Viewport-Koordinaten des Panels. Nötig, weil es `position: fixed` ist —
  // siehe Kommentar an `.nz-datepicker-panel` im SCSS.
  dpPos     = signal<{ top: number; left: number } | null>(null);

  // Ungefähre Panelmaße (Kopfzeile + 6 Wochenzeilen + Padding). Sie
  // entscheiden nur, ob nach unten oder nach oben aufgeklappt wird, deshalb
  // reicht eine Konstante statt einer Messung nach dem Rendern.
  private static readonly DP_HEIGHT = 330;
  private static readonly DP_WIDTH  = 260;
  private static readonly DP_GAP    = 6;

  // ── Formular ───────────────────────────────────────────────────────────────
  showForm  = signal(false);
  editId    = signal<string | null>(null);

  // Nur während der Aufklapp-Animation gesetzt. Sie klammert das `overflow:
  // hidden`, das der Grid-Trick braucht — bliebe es dauerhaft stehen, würde es
  // das Datums-Dropdown im Formular abschneiden. Zurückgesetzt wird per
  // (animationend), damit kein Timer die Dauer doppelt pflegen muss.
  editOpening = signal(false);

  form: FormState = this.emptyForm();

  // ── Detail-Ansicht ────────────────────────────────────────────────────────
  viewNotiz = signal<Notiz | null>(null);

  // ── Löschen-Bestätigung (schönes Modal statt Browser-confirm) ────────────
  confirmDeleteNotiz = signal<Notiz | null>(null);

  colorKeys: ColorKey[] = ['default', 'info', 'success', 'warn'];
  weekdayKeys = WEEKDAY_KEYS;

  // ── Haupt-Kalender computed ────────────────────────────────────────────────
  calDays = computed<CalCell[]>(() => {
    const y = this.calYear();
    const m = this.calMonth();
    const firstDow = (new Date(y, m, 1).getDay() + 6) % 7;
    const daysInMonth = new Date(y, m + 1, 0).getDate();
    const notizenDates = this.markedDates();
    const offene       = this.openDates();
    // Über `todayStr` statt über ein frisches Date: derselbe Tageswechsel-Timer
    // zieht dann auch die roten Markierungen nach, wenn die Seite über
    // Mitternacht offen bleibt.
    const heute = this.todayStr();

    const cells: CalCell[] = [];
    for (let blank = 0; blank < firstDow; blank++) {
      cells.push({ date: '', day: 0, cur: false, hasMark: false, overdue: false });
    }
    for (let d = 1; d <= daysInMonth; d++) {
      const dateStr = `${y}-${String(m + 1).padStart(2,'0')}-${String(d).padStart(2,'0')}`;
      cells.push({
        date: dateStr,
        day:  d,
        cur:  true,
        hasMark: notizenDates.has(dateStr),
        // Strikt kleiner als heute: der laufende Tag ist nicht überfällig, an
        // ihm ist bis zum Abend ja noch Zeit. ISO-Datumsstrings lassen sich
        // direkt vergleichen, weil sie von groß nach klein geschrieben sind.
        overdue: dateStr < heute && offene.has(dateStr),
      });
    }
    return cells;
  });

  // ── Date-Picker computed ───────────────────────────────────────────────────
  dpDays = computed<{ date: string; day: number; cur: boolean }[]>(() => {
    const y = this.dpYear();
    const m = this.dpMonth();
    const firstDow = (new Date(y, m, 1).getDay() + 6) % 7;
    const daysInMonth = new Date(y, m + 1, 0).getDate();

    const cells: { date: string; day: number; cur: boolean }[] = [];
    for (let blank = 0; blank < firstDow; blank++) {
      cells.push({ date: '', day: 0, cur: false });
    }
    for (let d = 1; d <= daysInMonth; d++) {
      const dateStr = `${y}-${String(m + 1).padStart(2,'0')}-${String(d).padStart(2,'0')}`;
      cells.push({ date: dateStr, day: d, cur: true });
    }
    return cells;
  });

  // ── Listen ────────────────────────────────────────────────────────────────
  // Die frühere Tagesliste ist entfallen — den ausgewählten Tag zeigt jetzt der
  // Zeitraum-Filter der Übersicht. `notizenForDay` hatte danach keinen Abnehmer
  // mehr und ist deshalb hier weg.

  /** Tagesdatum aus dem globalen State — dort zieht ein Timer es über
   *  Mitternacht nach. Vorher stand hier `readonly todayStr = localDateIso()`,
   *  und in einem Panel, das über Nacht offen bleibt, zeigte der Filter
   *  "Heute" danach dauerhaft den Vortag. */
  readonly todayStr = this.notizenState.today;

  allNotizen = computed<Notiz[]>(() =>
    [...this.notizen()].sort((a, b) => {
      const dc = a.date.localeCompare(b.date);
      if (dc !== 0) return dc;
      return (a.time ?? '99:99').localeCompare(b.time ?? '99:99');
    })
  );

  // ── Filter für "Alle Notizen" ─────────────────────────────────────────────
  // Der Zeitraum-Toggle deckt Heute/Woche/Monat/Alle ab, der Kalender links
  // liefert die fehlende Stufe: einen einzelnen, frei gewählten Tag ('day').
  // Beide schreiben in dasselbe Signal, damit die Liste immer genau einen
  // Zustand zeigt und nicht zwei widersprüchliche Auswahlen nebeneinander.
  // Startwert "today": beim Öffnen der Seite interessiert zuerst, was heute
  // ansteht — "Alle" ist einen Klick entfernt.
  rangeFilter = signal<RangeFilter>('today');

  /**
   * Die aktiven Chips. Mehrfachauswahl, deshalb ein Set statt eines einzelnen
   * Wertes — "Positiv und Warnung, aber nur die offenen" ist eine Frage, die
   * im Betrieb tatsächlich vorkommt.
   *
   * Ausgewertet wird fassettiert: innerhalb einer Gruppe ODER, zwischen den
   * Gruppen UND. "Offen" + "Positiv" heißt also "offen UND positiv", während
   * "Positiv" + "Warnung" beide Kategorien zeigt. Eine leere Gruppe schränkt
   * gar nicht ein — kein Chip aktiv = alles sichtbar.
   *
   * Ersetzt den früheren Knopf "Erledigte ausblenden": der konnte nur eine der
   * beiden Richtungen, "nur die erledigten" ging damit nicht.
   *
   * Das Set wird bei jeder Änderung neu erzeugt, nicht mutiert — ein Signal
   * vergleicht per Referenz und hätte eine Mutation nicht bemerkt.
   */
  chipFilter = signal<ReadonlySet<ChipKey>>(new Set());

  /** Reihenfolge und Beschriftung der Chips. Die Status-Beschriftungen kommen
   *  aus denselben Schlüsseln wie der Badge auf der Karte — stünde dort
   *  "Erledigt" und hier "Fertig", wäre nicht erkennbar, dass es dasselbe
   *  meint. */
  readonly chipOptions: { key: ChipKey; label: string; icon: string }[] = [
    { key: 'open',    label: 'notizen.status_open',   icon: 'radio_button_unchecked' },
    { key: 'done',    label: 'notizen.status_done',   icon: 'check_circle' },
    { key: 'default', label: 'notizen.color_default', icon: 'circle' },
    { key: 'info',    label: 'notizen.color_info',    icon: 'circle' },
    { key: 'success', label: 'notizen.color_success', icon: 'circle' },
    { key: 'warn',    label: 'notizen.color_warn',    icon: 'circle' },
  ];

  isChipActive(key: ChipKey): boolean {
    return this.chipFilter().has(key);
  }

  toggleChip(key: ChipKey): void {
    this.chipFilter.update(prev => {
      const next = new Set(prev);
      next.has(key) ? next.delete(key) : next.add(key);

      return next;
    });
  }

  /** Alle Chips zurücksetzen. Sitzt am Ende der Chip-Zeile und erscheint nur,
   *  wenn überhaupt etwas gewählt ist — sonst wäre es ein Knopf ohne Wirkung. */
  clearChips(): void {
    this.chipFilter.set(new Set());
  }

  chipFilterActive = computed(() => this.chipFilter().size > 0);

  // Ohne 'day' — der Tag wird über den Kalender gewählt, nicht über den Toggle.
  readonly rangeOptions: { key: RangeFilter; label: string; icon: string }[] = [
    { key: 'all',   label: 'notizen.filter_all',   icon: 'list' },
    { key: 'today', label: 'notizen.filter_today', icon: 'today' },
    { key: 'week',  label: 'notizen.filter_week',  icon: 'date_range' },
    { key: 'month', label: 'notizen.filter_month', icon: 'calendar_month' },
  ];

  /** Im Tages-Modus ist keiner der vier Knöpfe aktiv — stattdessen steht über
   *  der Liste ein Chip mit dem Datum. Sonst wüsste man nicht, warum nur ein
   *  Bruchteil der Notizen zu sehen ist. */
  dayFilterActive = computed(() => this.rangeFilter() === 'day');

  /** Montag–Sonntag der laufenden Woche. Montagsbasiert wie der Kalender oben
   *  ((getDay() + 6) % 7), damit "Woche" hier und dort dasselbe meint. Als
   *  computed über `todayStr`, damit der Zeitraum über Mitternacht mitwandert. */
  private readonly weekRange = computed<{ from: string; to: string }>(() => {
    const [y, m, d] = this.todayStr().split('-').map(Number);
    const dow = (new Date(y, m - 1, d).getDay() + 6) % 7;
    const mon = new Date(y, m - 1, d - dow);
    const sun = new Date(mon.getFullYear(), mon.getMonth(), mon.getDate() + 6);
    return { from: localDateIso(mon), to: localDateIso(sun) };
  });

  /** Erster und letzter Tag des laufenden Monats. Früher stand hier nur das
   *  Präfix "YYYY-MM" für einen startsWith-Vergleich; als echte Grenzen lässt
   *  sich derselbe Zeitraum auch an den Server schicken. */
  private readonly monthRange = computed<{ from: string; to: string }>(() => {
    const prefix = this.todayStr().slice(0, 7);
    const [y, m] = this.todayStr().split('-').map(Number);
    const last   = new Date(y, m, 0).getDate();   // Tag 0 des Folgemonats
    return { from: `${prefix}-01`, to: `${prefix}-${String(last).padStart(2, '0')}` };
  });

  /** Der aktive Zeitraum als Grenzenpaar, `null` für "Alle". Eine Quelle für
   *  drei Abnehmer: den Ladevorgang, den Anzeigefilter und `save()`. Vorher
   *  gab es dieselbe switch-Kaskade zweimal, und zwei Kopien laufen früher
   *  oder später auseinander.
   *
   *  `selected()` bewusst nur im Tages-Modus gelesen: sonst würde ein Klick in
   *  den Kalender einen Reload auslösen, obwohl die Liste ihn gar nicht
   *  auswertet. */
  private readonly activeRange = computed<{ from: string; to: string } | null>(() => {
    switch (this.rangeFilter()) {
      case 'day':   { const d = this.selected(); return { from: d, to: d }; }
      case 'today': { const d = this.todayStr(); return { from: d, to: d }; }
      case 'week':  return this.weekRange();
      case 'month': return this.monthRange();
      default:      return null;
    }
  });

  /** "Liegt dieses Datum im aktiven Zeitraum?" — serverseitig ist die Liste
   *  bereits so geschnitten, das hier fängt nur lokal eingefügte Notizen ab,
   *  bevor der Reload sie bestätigt. */
  private readonly rangePredicate = computed<(date: string) => boolean>(() => {
    const r = this.activeRange();
    if (r === null) return () => true;

    return d => d >= r.from && d <= r.to;
  });

  filteredNotizen = computed<Notiz[]>(() => {
    const inRange = this.rangePredicate();
    const chips   = this.chipFilter();

    // Die beiden Gruppen einmal vorab auseinandersortieren statt für jede
    // Notiz erneut: bei einem Monat mit hunderten Einträgen ist das derselbe
    // Filterdurchlauf ohne den Aufwand pro Zeile.
    const wantOpen = chips.has('open');
    const wantDone = chips.has('done');
    const colors   = this.colorKeys.filter(c => chips.has(c));

    const treffer = this.allNotizen().filter(n => {
      if (!inRange(n.date)) return false;

      // Beide oder keiner der Status-Chips aktiv heißt beides Mal: nicht
      // einschränken. "Offen UND erledigt" ist dieselbe Menge wie "egal".
      if (wantOpen !== wantDone && n.done !== wantDone) return false;

      // Leere Farbgruppe schränkt nicht ein.
      if (colors.length > 0 && !colors.includes(n.color)) return false;

      return true;
    });

    // Ohne aktiven Filter stehen offene Notizen oben, erledigte darunter —
    // innerhalb beider Gruppen bleibt es bei Datum, dann Uhrzeit. Das zählt
    // vor allem beim Blick auf einen vergangenen Tag: was dort noch offen ist,
    // ist der Grund, warum man hingeschaut hat, und soll nicht zwischen
    // abgehakten Einträgen gesucht werden müssen.
    //
    // Sobald ein Chip aktiv ist, bleibt die Liste rein chronologisch: die
    // Auswahl hat die Gruppierung dann schon getroffen, ein zweites Mal
    // umzusortieren würde die erwartete Reihenfolge nur verschieben.
    if (chips.size > 0) return treffer;

    return treffer.sort((a, b) => Number(a.done) - Number(b.done));
  });

  /** Für die Leer-Meldung: liegt es am Filter oder gibt es wirklich nichts?
   *  Über `markedDates` statt über `notizen()` — letzteres enthält seit der
   *  Zeitraum-Ladung nur noch den aktiven Ausschnitt und wäre damit im
   *  Leerfall immer leer, die Meldung also immer "noch keine Notizen". */
  hasNotizenButFiltered = computed(() =>
    this.markedDates().size > 0 && this.filteredNotizen().length === 0
  );

  /**
   * Escape schließt die oberste offene Ebene — Datepicker vor Lösch-Modal vor
   * Detailansicht. Vorher ging beides nur per Klick daneben, während das
   * Float-Panel auf derselben Seite sehr wohl auf Escape reagierte.
   *
   * Das offene Float-Panel hat Vorrang: es liegt über allem und schließt sich
   * selbst. Es stoppt den Escape dort auch für alle weiteren document-Listener,
   * sodass dieser Handler dann gar nicht mehr anläuft — vorher klappten beide
   * Ebenen auf einen Tastendruck zu. Die Abfrage unten bleibt trotzdem stehen:
   * sie ist der zweite Riegel, falls die Reihenfolge der Listener sich einmal
   * dreht (sie hängt daran, dass das Layout vor der gerouteten Seite entsteht).
   */
  @HostListener('document:keydown.escape')
  onEsc(): void {
    if (this.notizenState.panelOpen()) return;

    if (this.dpOpen())               { this.dpOpen.set(false); return; }
    if (this.confirmDeleteNotiz())   { this.cancelDelete();    return; }
    if (this.viewNotiz())            { this.closeView(); }
  }

  // ── Klick außerhalb schließt Picker ───────────────────────────────────────
  @HostListener('document:click', ['$event'])
  onDocClick(e: MouseEvent): void {
    if (!this.dpOpen()) return;
    const target = e.target as HTMLElement;
    if (!target.closest('.nz-datepicker-wrap')) {
      this.dpOpen.set(false);
    }
  }

  constructor() {
    // `calYear`, `calMonth` und `selected` werden bei der Konstruktion einmal
    // aus `new Date()` gesetzt. In einem Panel, das über Nacht offen bleibt,
    // markierte der Kalender danach weiter den Vortag und `openNew()` legte
    // ihn als Datum vor, während die Liste bereits den neuen Tag zeigte.
    //
    // `untracked` um den Rumpf: der Effect soll ausschließlich am Tageswechsel
    // hängen. Läse er `rangeFilter` oder `selected` mitverfolgt, würde er bei
    // jedem Kalenderklick erneut laufen und `focusNotiz()` die gerade gesetzte
    // Monatsansicht sofort wieder auf heute zurückdrehen.
    effect(() => {
      const heute = this.todayStr();
      untracked(() => {
        // Ein bewusst gewählter Tag bleibt stehen — wer im Kalender auf den
        // 24.12. geklickt hat, will um Mitternacht nicht weggerissen werden.
        if (this.rangeFilter() === 'day') return;
        this.selected.set(heute);
        this.calYear.set(+heute.slice(0, 4));
        this.calMonth.set(+heute.slice(5, 7) - 1);
      });
    }, { allowSignalWrites: true });

    // Zeitraum gewechselt → passende Notizen holen. Als Effect statt als
    // Aufruf in jedem Klick-Handler: `rangeFilter` wird an fünf Stellen
    // gesetzt (Toggle, Kalenderklick, Chip-Reset, save(), Mitternacht), und
    // eine davon zu vergessen hieße, eine stille Falschanzeige einzubauen.
    // Läuft auch für den ersten Wert — deshalb braucht ngOnInit kein load().
    effect(() => {
      const range = this.activeRange();
      untracked(() => this.load(range));
    }, { allowSignalWrites: true });

    // Änderung aus dem Float-Panel: das hängt im Admin-Layout und ist auch auf
    // dieser Seite sichtbar. Ohne diesen Effect blieben die Karten hier auf
    // "offen" stehen, während das Panel sie bereits abgehakt hat.
    // `silent` — ein Spinner für eine Änderung, die woanders passiert ist,
    // wäre nur Flackern.
    effect(() => {
      const rev = this.notizenState.revision();
      if (rev === this.seenRevision) return;
      this.seenRevision = rev;
      // Nur die Liste, nicht `loadDates()`: das Panel kann ausschließlich
      // abhaken, und "erledigt" verschiebt keinen Kalenderpunkt — die Tage mit
      // Notizen bleiben dieselben.
      untracked(() => this.load(this.activeRange(), true));
    }, { allowSignalWrites: true });
  }

  /** Letzter vom Float-Panel gesehener Änderungsstand. Ohne diesen Vergleich
   *  würde der Effect schon bei seinem ersten Durchlauf laden und den Request
   *  des Zeitraum-Effects verdoppeln. */
  private seenRevision = this.notizenState.revision();

  // ── Lifecycle ─────────────────────────────────────────────────────────────
  ngOnInit(): void {
    this.loadDates();
    // Capture-Phase am document statt @HostListener('window:scroll'): Der
    // Inhaltsbereich des Admin-Layouts scrollt selbst (overflow-y: auto in
    // admin-layout.component.scss), und Scroll-Events einzelner Elemente
    // blubbern nicht bis zum window hoch. Der HostListener lief auf dieser
    // Seite deshalb nie an, und das fix positionierte Datums-Panel blieb beim
    // Scrollen an seiner eingefrorenen Stelle stehen. In der Capture-Phase
    // sieht man jedes Scrollen, egal in welchem Container — das kann
    // @HostListener nicht ausdrücken, darum von Hand.
    document.addEventListener('scroll', this.onAnyScroll, NotizenComponent.SCROLL_OPTS);
  }

  ngOnDestroy(): void {
    document.removeEventListener('scroll', this.onAnyScroll, NotizenComponent.SCROLL_OPTS);
    // Beide Timer schreiben in Signals dieser Komponente. Verlässt der Nutzer
    // die Seite vorher, lief der Callback ins Leere — harmlos, aber unnötig.
    clearTimeout(this.errorTimer);
    clearTimeout(this.savedTimer);
  }

  private static readonly SCROLL_OPTS = { capture: true, passive: true } as const;

  /** Als Feld gebunden, damit addEventListener und removeEventListener
   *  dieselbe Referenz sehen. */
  private readonly onAnyScroll = (): void => this.closeDatePicker();

  /**
   * Lädt die Notizen des übergebenen Zeitraums (`null` = alle).
   *
   * `silent` unterdrückt den Spinner. Das ist für Nachladen gedacht, das der
   * Nutzer nicht angestoßen hat — etwa nachdem im Float-Panel etwas abgehakt
   * wurde. Die Liste stünde sonst für einen Wimpernschlag leer da, obwohl sich
   * an ihr fast nichts ändert.
   */
  private load(range: { from: string; to: string } | null, silent = false): void {
    const token = ++this.loadToken;
    if (!silent) this.loading.set(true);
    // Nur beim vom Nutzer ausgelösten Laden den Fehlerbanner räumen. Ein
    // stilles Nachladen aus dem Float-Panel kann mitten in der Lesezeit
    // eintreffen und wischte die Meldung weg, bevor sie jemand gesehen hatte —
    // der Nutzer klickte "Löschen", bekam einen Fehler und die Seite sah
    // eine Sekunde später wieder aus, als wäre nichts passiert.
    if (!silent) this.clearActionError();
    this.svc.getAll(range?.from, range?.to).subscribe({
      next: list => {
        if (token !== this.loadToken) return;
        this.notizen.set(list);
        this.loading.set(false);
        // Die Detailansicht hält eine Kopie der Notiz, keine Referenz auf den
        // Listeneintrag. Ohne diesen Abgleich zeigte sie nach jedem Nachladen
        // weiter den Stand von vorhin — und "Bearbeiten" öffnete das Formular
        // mit veralteten Werten. Nicht gefundene Notizen bleiben stehen: sie
        // sind meist nur aus dem Zeitraum gefallen, nicht gelöscht.
        const open = this.viewNotiz();
        if (open) {
          const fresh = list.find(n => n.id === open.id);
          if (fresh) this.viewNotiz.set(fresh);
        }
      },
      error: err => {
        if (token !== this.loadToken) return;
        this.loading.set(false);
        this.fail(err, 'notizen.err_load');
      },
    });
  }

  /**
   * Laufende Nummer des jüngsten Ladevorgangs. Jeder Request merkt sich seine
   * und verwirft sein Ergebnis, wenn inzwischen ein neuerer gestartet ist.
   *
   * Nötig, seit jeder Klick auf Heute/Woche/Monat einen eigenen Request
   * auslöst: schnell hintereinander geklickt laufen mehrere parallel, und ohne
   * diesen Vergleich gewinnt der, der zuletzt antwortet — nicht der, der
   * zuletzt geklickt wurde. Bei träger Verbindung zeigte die Liste dann einen
   * anderen Zeitraum als der aktive Filter.
   *
   * Nebeneffekt, der ebenso wichtig ist: eine stille Antwort aus dem
   * Float-Panel darf den Spinner eines noch laufenden Filterwechsels nicht
   * abschalten. Da sie dann eine veraltete Nummer trägt, tut sie es nicht mehr.
   */
  private loadToken = 0;

  /**
   * Entwertet alle gerade laufenden Listen-Requests, ohne einen neuen zu
   * starten.
   *
   * Nach Speichern, Abhaken und Löschen pflegen wir das Ergebnis von Hand in
   * die Liste ein — das ist der Grund, warum die Karte sofort umspringt. Lief
   * zu diesem Zeitpunkt noch ein GET (etwa der stille aus dem Float-Panel oder
   * ein eben angeklickter Filterwechsel), traf dessen Antwort danach ein und
   * überschrieb die Liste mit dem Serverstand von VOR der Änderung: die gerade
   * gelöschte Notiz war wieder da, das Häkchen wieder weg. Erst der nächste
   * Reload räumte das auf.
   */
  private invalidateRunningLoads(): void {
    this.loadToken++;
  }

  /** Die Kalendermarkierungen. Muss nach jeder Änderung mitlaufen: eine neue
   *  Notiz kann einen bisher leeren Tag markieren, eine gelöschte die letzte
   *  eines Tages gewesen sein. Fehler bleiben still — fehlende Punkte im
   *  Kalender sind kein Grund für ein Fehlerbanner über der Liste. */
  private loadDates(): void {
    // Eigener Zähler, gleiche Begründung wie bei `loadToken`: Speichern,
    // Abhaken und Löschen stoßen jeweils ein loadDates() an. Kommen zwei davon
    // kurz nacheinander, kann die ältere Antwort zuletzt eintreffen und der
    // Kalender zeigte wieder die Punkte von vor der letzten Änderung — ein
    // gerade gelöschter Tag blieb markiert.
    const token = ++this.datesToken;

    this.svc.getDates().subscribe({
      next: res => {
        if (token !== this.datesToken) return;
        this.markedDates.set(new Set(res.all));
        this.openDates.set(new Set(res.open));
        this.datesLoaded.set(true);
      },
      // Auch im Fehlerfall freigeben: sonst bliebe der Leerblock für immer
      // verborgen, weil die Bedingung unten nie wahr wird.
      error: () => {
        if (token !== this.datesToken) return;
        this.datesLoaded.set(true);
      },
    });
  }

  private datesToken = 0;

  /** Eine geänderte Notiz in Liste und offener Detailansicht ersetzen — siehe
   *  den Kommentar zur Kopie in `load()`. */
  private applyUpdated(updated: Notiz): void {
    this.notizen.update(list => list.map(n => n.id === updated.id ? updated : n));
    if (this.viewNotiz()?.id === updated.id) this.viewNotiz.set(updated);
  }

  /** Einheitliche Fehlerausgabe: bevorzugt die Meldung des Backends, sonst den
   *  übersetzten Text hinter `fallbackKey`. Der Banner blendet sich nach 6
   *  Sekunden aus, damit er nicht dauerhaft über der Liste kleben bleibt. */
  private fail(err: unknown, fallbackKey: string): void {
    const msg = (err as { error?: { error?: string } })?.error?.error
      ?? this.translate.instant(fallbackKey);
    // Vorherigen Timer abräumen, sonst gilt bei zwei Fehlern kurz
    // hintereinander noch der erste: der zweite Banner verschwände schon nach
    // dem Rest von dessen sechs Sekunden statt nach eigenen.
    clearTimeout(this.errorTimer);
    this.actionError.set(msg);
    this.errorTimer = setTimeout(() => this.actionError.set(null), 6000);
  }

  /** Fehlerbanner samt Timer löschen. Ohne das Abräumen könnte ein noch
   *  laufender Timer einen frisch gesetzten Banner vorzeitig leeren. */
  private clearActionError(): void {
    clearTimeout(this.errorTimer);
    this.actionError.set(null);
  }

  // Timer-Handles, damit ngOnDestroy sie abräumen kann: beide schreiben in
  // Signals dieser Komponente. Verlässt der Nutzer die Seite innerhalb der
  // Wartezeit, feuerte der Callback bisher in eine zerstörte Komponente.
  private errorTimer?: ReturnType<typeof setTimeout>;
  private savedTimer?: ReturnType<typeof setTimeout>;

  // ── Haupt-Kalender Navigation ─────────────────────────────────────────────
  prevMonth(): void {
    if (this.calMonth() === 0) { this.calMonth.set(11); this.calYear.update(y => y - 1); }
    else { this.calMonth.update(m => m - 1); }
  }

  nextMonth(): void {
    if (this.calMonth() === 11) { this.calMonth.set(0); this.calYear.update(y => y + 1); }
    else { this.calMonth.update(m => m + 1); }
  }

  /** Klick auf einen Kalendertag: Liste auf genau diesen Tag filtern. Ohne das
   *  wäre der Kalender reine Dekoration — der Zeitraum-Toggle kennt nur
   *  Heute/Woche/Monat/Alle und käme an ein einzelnes Datum nie heran. */
  selectDay(dateStr: string): void {
    if (!dateStr) return;
    this.selected.set(dateStr);
    this.rangeFilter.set('day');
    this.viewNotiz.set(null);
    // editId mit abräumen — ein offenes Inline-Formular würde sonst
    // weiterlaufen, während die Liste darunter auf einen anderen Tag wechselt.
    this.showForm.set(false);
    this.editId.set(null);
    this.dpOpen.set(false);
  }

  /** Zurück aus dem Tages-Modus. "today" statt "all", weil der Tagesblick in
   *  aller Regel vom heutigen Tag aus gestartet wurde. */
  clearDayFilter(): void {
    this.rangeFilter.set('today');
    this.selected.set(this.todayStr());
  }

  /** Klick auf eine Karte in der Übersicht: Detailansicht öffnen und den
   *  Kalender auf den passenden Monat schieben, damit man sieht, wo man ist.
   *  Bewusst ohne `selectDay()` — sonst würde ein Klick auf eine Notiz die
   *  Liste unter dem Finger auf deren Tag zusammenschrumpfen. */
  focusNotiz(n: Notiz): void {
    this.openView(n);
    this.selected.set(n.date);
    this.calYear.set(+n.date.slice(0, 4));
    this.calMonth.set(+n.date.slice(5, 7) - 1);
  }

  isSelected(dateStr: string): boolean { return this.selected() === dateStr; }

  // Über `todayStr` statt über ein frisches localDateIso(): sonst springt die
  // Kalendermarkierung um Mitternacht, während die Liste noch beim alten Tag
  // steht — genau die Inkonsistenz, die der Signal-Umbau beseitigen soll.
  isToday(dateStr: string): boolean { return dateStr === this.todayStr(); }

  // ── Date-Picker Navigation ────────────────────────────────────────────────
  openDatePicker(e: MouseEvent): void {
    e.stopPropagation();
    if (this.dpOpen()) { this.dpOpen.set(false); return; }

    // Picker auf aktuelles form.date initialisieren
    if (this.form.date) {
      const [y, m] = this.form.date.split('-').map(Number);
      this.dpYear.set(y);
      this.dpMonth.set(m - 1);
    }
    this.positionDatePicker(e.currentTarget as HTMLElement);
    this.dpOpen.set(true);
  }

  /** Setzt das Panel unter den Trigger — oder darüber, wenn unten kein Platz
   *  mehr ist. Ohne den Flip ragt es bei Karten am unteren Listenrand aus dem
   *  Fenster, und seitlich wird auf den sichtbaren Bereich geklemmt. */
  private positionDatePicker(trigger: HTMLElement | null): void {
    if (!trigger) return;
    const r   = trigger.getBoundingClientRect();
    const { DP_HEIGHT: h, DP_WIDTH: w, DP_GAP: gap } = NotizenComponent;

    const fitsBelow = r.bottom + gap + h <= window.innerHeight;
    this.dpPos.set({
      top:  fitsBelow ? r.bottom + gap : Math.max(8, r.top - gap - h),
      left: Math.min(Math.max(8, r.left), window.innerWidth - w - 8),
    });
  }

  /** Beim Scrollen oder Größenändern stimmen die eingefrorenen Koordinaten
   *  nicht mehr — dann lieber schließen als daneben stehen lassen. Scrollen
   *  meldet der document-Listener aus ngOnInit, Größenänderungen dieser
   *  HostListener: `resize` gibt es nur am window und bekommt man dort auch. */
  @HostListener('window:resize')
  closeDatePicker(): void {
    if (this.dpOpen()) this.dpOpen.set(false);
  }

  dpPrevMonth(): void {
    if (this.dpMonth() === 0) { this.dpMonth.set(11); this.dpYear.update(y => y - 1); }
    else { this.dpMonth.update(m => m - 1); }
  }

  dpNextMonth(): void {
    if (this.dpMonth() === 11) { this.dpMonth.set(0); this.dpYear.update(y => y + 1); }
    else { this.dpMonth.update(m => m + 1); }
  }

  dpSelectDay(dateStr: string, e: MouseEvent): void {
    if (!dateStr) return;
    e.stopPropagation();
    this.form.date = dateStr;
    this.dpOpen.set(false);
  }

  dpIsSelected(dateStr: string): boolean { return this.form.date === dateStr; }
  dpIsToday(dateStr: string): boolean { return dateStr === this.todayStr(); }

  // ── Formular ──────────────────────────────────────────────────────────────
  openNew(): void {
    // Im Tages-Modus der im Kalender gewählte Tag, sonst heute. Vorher stand
    // hier immer `selected()` — mitsamt einem `?? undefined`, das ins Leere
    // lief, weil `selected` ein nicht-nullbares signal<string> ist.
    this.form = this.emptyForm(
      this.rangeFilter() === 'day' ? this.selected() : this.todayStr()
    );
    this.editId.set(null);
    this.viewNotiz.set(null);
    this.dpOpen.set(false);
    this.showForm.set(true);
  }

  openEdit(n: Notiz): void {
    this.form = {
      date: n.date,
      time: n.time ?? '',
      allDay: !n.time,
      title: n.title,
      text: n.text,
      color: n.color,
    };
    this.editId.set(n.id);
    this.editOpening.set(true);
    this.viewNotiz.set(null);
    this.dpOpen.set(false);
    this.showForm.set(true);
  }

  cancelForm(): void {
    this.showForm.set(false);
    this.editId.set(null);
    this.dpOpen.set(false);
  }

  /** "Uhrzeit wählen" ist aktiv, aber das Feld ist leer. Ohne diese Sperre
   *  ging der Datensatz mit `time: null` raus — das Backend liest null als
   *  "ganzer Tag", und nach dem Reload stand auf der Karte "Ganzer Tag",
   *  obwohl das Formular das Gegenteil anzeigte. */
  get timeMissing(): boolean {
    return !this.form.allDay && !this.form.time;
  }

  /** Ein natives `<input type="time">` klappt seine Auswahl nur über das
   *  Uhr-Symbol am rechten Rand aus — ein Klick auf die restliche Fläche setzt
   *  bloß den Cursor in Stunde oder Minute. Das Symbol ist winzig, und wer es
   *  verfehlt, hält das Feld für kaputt. `showPicker()` öffnet dieselbe
   *  Auswahl, die der Browser auch selbst zeigt.
   *
   *  Der Aufruf verlangt eine frische Nutzergeste (die haben wir, der Klick ist
   *  sie) und fehlt in älteren Browsern ganz. Beides ist abgesichert: ohne
   *  Unterstützung bleibt es beim bisherigen Verhalten, tippen geht weiterhin. */
  openTimePicker(e: Event): void {
    const el = e.target as HTMLInputElement & { showPicker?: () => void };

    try {
      el.showPicker?.();
    } catch {
      // NotAllowedError o. Ä. — das Feld bleibt per Tastatur bedienbar.
    }
  }

  save(): void {
    if (!this.form.title.trim() || this.timeMissing) return;
    const dto: CreateNotizDto = {
      date:  this.form.date,
      time:  this.form.allDay ? null : (this.form.time || null),
      title: this.form.title.trim(),
      text:  this.form.text.trim(),
      color: this.form.color,
    };
    this.saving.set(true);
    this.clearActionError();
    const id = this.editId();
    const req$ = id ? this.svc.update(id, dto) : this.svc.create(dto);

    req$.subscribe({
      next: result => {
        this.invalidateRunningLoads();
        if (id) {
          this.applyUpdated(result);
        } else {
          this.notizen.update(list => [...list, result]);
        }
        // Der Tag kann jetzt (oder nicht mehr) einen Punkt im Kalender tragen.
        this.loadDates();
        this.saving.set(false);
        this.saved.set(true);
        clearTimeout(this.savedTimer);
        this.savedTimer = setTimeout(() => this.saved.set(false), 2000);
        this.showForm.set(false);
        this.editId.set(null);
        const [y, mo] = result.date.split('-').map(Number);
        this.calYear.set(y);
        this.calMonth.set(mo - 1);
        this.selected.set(result.date);

        // Liegt das Datum außerhalb des aktiven Zeitraums, wäre die Notiz
        // gespeichert, aber nirgends zu sehen: Filter "Heute" plus eine Notiz
        // für nächsten Dienstag ergab eine leere Liste und keinerlei Hinweis,
        // dass etwas passiert ist. Der Tagesfilter springt deshalb auf ihr
        // Datum — `selected` steht dafür schon eine Zeile höher richtig.
        if (!this.rangePredicate()(result.date)) {
          this.rangeFilter.set('day');
        }
        // Globalen Float-State aktualisieren (erscheint sofort wenn fällig)
        this.notizenState.load();
      },
      error: err => {
        // Formular bewusst offen lassen — die Eingaben sollen nicht verloren
        // gehen, nur weil der Request gescheitert ist.
        this.saving.set(false);
        this.fail(err, 'notizen.err_save');
      },
    });
  }

  toggleDone(n: Notiz, e: MouseEvent): void {
    e.stopPropagation();
    // Zielzustand aus der Karte ableiten und mitschicken — der Server toggelt
    // nicht mehr selbst, siehe NotizenService.setDone().
    this.clearActionError();
    this.svc.setDone(n.id, !n.done).subscribe({
      next: updated => {
        this.invalidateRunningLoads();
        this.applyUpdated(updated);
        // Der Erledigt-Status entscheidet mit über die rote Markierung im
        // Kalender: die letzte offene Notiz eines vergangenen Tages abzuhaken
        // muss dessen Einfärbung sofort nehmen, nicht erst beim nächsten
        // Seitenaufruf.
        this.loadDates();
        this.notizenState.load();
      },
      error: err => this.fail(err, 'notizen.err_status'),
    });
  }

  askDelete(n: Notiz): void {
    this.confirmDeleteNotiz.set(n);
  }

  cancelDelete(): void {
    this.confirmDeleteNotiz.set(null);
  }

  confirmDelete(): void {
    const n = this.confirmDeleteNotiz();
    if (!n) return;
    this.confirmDeleteNotiz.set(null);
    this.clearActionError();
    this.svc.delete(n.id).subscribe({
      next: () => {
        this.invalidateRunningLoads();
        this.notizen.update(list => list.filter(x => x.id !== n.id));
        if (this.viewNotiz()?.id === n.id) this.viewNotiz.set(null);
        if (this.editId() === n.id) this.cancelForm();
        // War das die letzte Notiz des Tages, fällt sein Kalenderpunkt weg.
        this.loadDates();
        this.notizenState.load();
      },
      error: err => this.fail(err, 'notizen.err_delete'),
    });
  }

  /** Räumt bewusst auch `editId` ab: sonst bliebe beim Klick auf eine gerade
   *  bearbeitete Karte das Inline-Formular offen (sein *ngIf hängt an editId),
   *  während oben zusätzlich die Detail-Ansicht aufgeht — zwei Ansichten
   *  derselben Notiz nebeneinander. */
  openView(n: Notiz): void {
    this.viewNotiz.set(n);
    this.showForm.set(false);
    this.editId.set(null);
    this.dpOpen.set(false);
  }
  closeView(): void { this.viewNotiz.set(null); }

  // ── Helpers ───────────────────────────────────────────────────────────────
  /** "YYYY-MM-DD" → "DD.MM.YYYY". Leere Eingabe ergibt einen leeren String
   *  statt "undefined.undefined.undefined" — auftreten sollte sie nicht, aber
   *  ein halb gerenderter Platzhalter wäre die schlechtere Art, das zu merken. */
  formatDate(s: string): string {
    if (!s) return '';
    const [y, m, d] = s.split('-');

    return `${d}.${m}.${y}`;
  }

  private emptyForm(date?: string): FormState {
    return {
      date:   date ?? localDateIso(),
      time:   '',
      allDay: true,
      title:  '',
      text:   '',
      color:  'default',
    };
  }

  creatorLabel(createdBy: NotizCreatedBy | null): string {
    if (!createdBy) return '';
    const num = createdBy.employeeNumber !== null
      ? `#${String(createdBy.employeeNumber).padStart(2, '0')} `
      : '';
    return `${num}${createdBy.name}`;
  }

  trackById(_: number, n: Notiz): string { return n.id; }

  /** Die Leerzellen vor dem Monatsersten haben alle `date === ''`. Als
   *  trackBy-Wert wären das bis zu sechs identische Schlüssel in derselben
   *  Schleife: *ngFor verkraftet das zwar noch, die DOM-Wiederverwendung beim
   *  Monatswechsel ist dann aber nicht mehr vorhersagbar — und in einem
   *  @for-Block wäre es ein harter NG0955. Der Index macht sie eindeutig. */
  trackByDate(i: number, c: { date: string }): string { return c.date || `blank-${i}`; }
}

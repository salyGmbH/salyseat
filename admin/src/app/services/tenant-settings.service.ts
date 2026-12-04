import { Injectable, inject, signal } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable, catchError, of, tap, throwError } from 'rxjs';
import { StatusColor } from './status-colors.service';
import { ThemeMode, ThemeService } from './theme.service';

export interface ConfigItem {
  key: string;
  label: string;
  color: string;
  icon?: string;
}

// ─── Widget-Design-Typen ───────────────────────────────────────────────────────

export type WidgetLayoutMode  = 'card' | 'sidebar' | 'stacked' | 'planner';
export type TextAlignment     = 'left' | 'center' | 'right';
export type FontFamilyKey     = 'system' | 'modern' | 'classic' | 'serif' | 'rounded' | 'mono';
export type FontSizeKey       = 'compact' | 'standard' | 'large';
export type CornerRadiusKey   = 'square' | 'soft' | 'pill';

export type PageBackgroundType = 'color' | 'image';

export interface PageBackground {
  type:  PageBackgroundType;
  /** Hex-Farbe (type=color) oder Upload-URL (type=image). */
  value: string;
  /** Farbverlauf aktiviert (nur type=color). */
  gradient?: boolean;
  /** Zweite Farbe für den Farbverlauf. */
  gradientColor2?: string;
}

export interface WidgetDesignSettings {
  layout:           WidgetLayoutMode;
  /**
   * Hero-Foto des Karten-Stils (Design 1). Hieß früher schlicht "Hauptbild" und
   * wurde vom Hotel-Stil mitbenutzt — ein Upload landete dadurch in beiden
   * Layouts, ein Entfernen löschte es in beiden. Seit `sidebarImage` existiert,
   * gehört dieses Feld ausschließlich dem Karten-Stil.
   */
  imageUrl:         string | null;
  /**
   * Hintergrundbild des Hotel-Stils (Design 2). Eigenes Feld, damit Karten- und
   * Hotel-Stil unabhängig voneinander bebildert werden können.
   * `undefined` = noch nie gespeichert → Altwert aus `imageUrl` übernehmen.
   */
  sidebarImage?:    string | null;
  headingTitle:     string;
  headingSubtitle:  string;
  headingAlignment: TextAlignment;
  showSubtitle:     boolean;
  fontFamily:       FontFamilyKey;
  fontSize:         FontSizeKey;
  colorPrimary:     string;
  colorText:        string;
  colorBackground:  string;
  /** Hintergrundfarbe der Widget-Kachel (unabhängig von colorBackground). */
  cardBackground:   string;
  /** Hintergrundbild der Widget-Kachel (Design 1 Karten-Stil). Überschreibt cardBackground wenn gesetzt. */
  cardBackgroundImage?: string | null;
  /** Hintergrundbild für Design 2 (Hotel-Stil). Überschreibt pageBackground wenn gesetzt. */
  sidebarBackgroundImage?: string | null;
  /** Hintergrundbild für Design 3 (Stacked-Stil). Überschreibt pageBackground wenn gesetzt. */
  stackedBackgroundImage?: string | null;
  /** Hintergrundbild für Design 4 (Planner-Stil). Überschreibt pageBackground wenn gesetzt. */
  plannerBackgroundImage?: string | null;
  /** Hintergrund des gesamten Seiten-Body: Farbe oder Bild. */
  pageBackground:   PageBackground;
  buttonLabel:      string;
  cornerRadius:     CornerRadiusKey;
}

// ─── SALY-Markenfarben ────────────────────────────────────────────────────────
// Direkt aus saly-logo.svg entnommen, damit das Standard-Widget eines neuen
// Kunden ohne jede Anpassung nach unserem System aussieht.
export const SALY_NAVY      = '#1A2840'; // Logo-Dunkelblau — Panels
export const SALY_NAVY_DEEP = '#0A1525'; // Logo-Schatten   — Seitenverlauf
export const SALY_GOLD      = '#FFC107'; // Logo-Gold       — Markenfarbe/CTA
export const SALY_CARD_DARK = '#1E2B47'; // Kachel im Dunkelmodus (wie Admin)
export const SALY_TEXT_LIGHT= '#EAF0FA'; // Schrift auf dunkler Kachel
export const SALY_PAGE_TOP  = '#050B16'; // Seitenverlauf oben (fast schwarz)
export const SALY_PAGE_BTM  = '#101A2C'; // Seitenverlauf unten

export const DEFAULT_WIDGET_DESIGN: WidgetDesignSettings = {
  layout:           'card',
  imageUrl:         null,
  // sidebarImage steht hier BEWUSST nicht drin. Der WidgetDesignService lädt
  // per { ...DEFAULT_WIDGET_DESIGN, ...gespeicherteSettings } — ein Default
  // würde das Feld also auch für Tenants auf null setzen, die noch nie mit
  // getrennten Bildern gespeichert haben. Genau diese unterscheiden wir aber
  // über `undefined`, um ihren alten imageUrl-Hintergrund zu übernehmen.
  headingTitle:     'Tisch reservieren',
  headingSubtitle:  'bei Restaurant',
  headingAlignment: 'center',
  showSubtitle:     true,
  // Helvetica-Stack statt System-Default: ruhiger, weniger "Betriebssystem",
  // und auf Windows wie macOS praktisch identisch.
  fontFamily:       'classic',
  fontSize:         'standard',
  // Gold als Markenfarbe: sitzt auf dem CTA und allen aktiven Zuständen und
  // ist damit der einzige helle Punkt in einer sonst dunkelblauen Oberfläche.
  // Die Button-Schrift wird NICHT hart gesetzt, sondern aus dem Kontrast zur
  // Markenfarbe berechnet (--preview-on-primary), sonst wäre Weiß auf Gold
  // mit 1,7:1 unlesbar.
  colorPrimary:     SALY_GOLD,
  colorText:        SALY_TEXT_LIGHT,
  // Dunkle Kachel auf noch dunklerem Seitenverlauf — dieselbe Staffelung wie
  // im Admin (Panel heller als Seite). Vorher lief Grau auf Grau.
  colorBackground:  SALY_CARD_DARK,
  cardBackground:   SALY_CARD_DARK,
  cardBackgroundImage:    null,
  sidebarBackgroundImage: null,
  stackedBackgroundImage: null,
  plannerBackgroundImage: null,
  // Seite deutlich dunkler als die Kachel. Beide lagen zwischenzeitlich bei
  // ~1,0:1 Kontrast zueinander, die Kachel verschwand also im Hintergrund.
  pageBackground:   {
    type:           'color',
    value:          SALY_PAGE_TOP,
    gradient:       true,
    gradientColor2: SALY_PAGE_BTM,
  },
  buttonLabel:      'Reservieren',
  cornerRadius:     'soft',
};

// ─── Gutschein-Design-Typen ───────────────────────────────────────────────────

export interface GutscheinDesignSettings {
  title:        string;
  subtitle:     string;
  btnLabel:     string;
  fontFamily:   FontFamilyKey;
  fontSize:     FontSizeKey;
  bgMode:       'color' | 'image';
  bgColor:      string;
  bgImage:      string | null;
  /**
   * Hintergrundfarbe der Gutschein-Kachel selbst (nicht der Fläche dahinter).
   * Optional, `null` = Automatik: die Kachel leitet sich aus bgColor ab.
   * Dadurch sehen Designs, die vor Einführung des Feldes gespeichert wurden,
   * unverändert aus.
   */
  cardColor?:   string | null;
  colorPrimary: string;
  colorText:    string;
  radius:       CornerRadiusKey;
}

// ─── Tenant-UI-Settings ───────────────────────────────────────────────────────

export type WidgetLang = 'de' | 'en';
export type AdminLang = 'de' | 'en';

export interface TenantUiSettings {
  /** Wird vom Backend automatisch mitgeliefert — nie manuell setzen. */
  _publicKey?: string;
  /** Anzeigesprache des Admin-Panels. Default: 'de' */
  adminLanguage?: AdminLang;
  /** Anzeigesprache des Buchungs-Widgets. Default: 'de' */
  widgetLanguage?: WidgetLang;
  statuses?: StatusColor[];
  statusView?: 'card' | 'text' | 'svg';
  hinweise?: ConfigItem[];
  hinweisView?: 'text' | 'svg';
  gasttypen?: ConfigItem[];
  gastView?: 'text' | 'svg';
  /** Liste der vom Restaurant ausgewählten Allergene + persönliche Farb-/Icon-Wahl. */
  allergene?: ConfigItem[];
  allergenView?: 'text' | 'svg';
  sortMode?: 'status' | 'time' | 'combined';

  /**
   * Timing-Defaults für Reservierungen — werden vom Restaurant in
   * Einstellungen → Reservierungen gepflegt und sowohl in der Admin
   * (Auto-Status-Wechsel auf "Zeit abgelaufen") als auch im Widget
   * (Slot-Verfügbarkeitsprüfung) verwendet.
   */
  reservationTiming?: ReservationTimingSettings;

  /** Optisches Erscheinungsbild des Buchungs-Widgets. */
  widgetDesign?: WidgetDesignSettings;

  /** Funktionale Widget-Einstellungen (Intervall, Räume, Pflichtfelder usw.). */
  widgetFunctional?: WidgetFunctionalSettings;

  /** Rollen-Berechtigungsmatrix: role → permissionKey → boolean */
  permissions?: Record<string, Record<string, boolean>>;

  /**
   * Mitarbeiter-ID-Abfrage: wenn aktiv, muss bei den ausgewählten Aktionen die
   * Mitarbeiter-Nummer angegeben werden — rein zur Nachvollziehbarkeit (Audit-Trail),
   * keine Berechtigungsprüfung. `actions` fehlt bei Alt-Konfigurationen → dann gelten
   * die bisherigen Reservierungs-Aktionen (siehe StaffIdCheckService).
   * Änderungen erfordern serverseitig einen Admin-Mitarbeiter (actingEmployeeNumber).
   */
  staffIdCheck?: {
    enabled: boolean;
    actions?: Partial<Record<string, boolean>>;
    /**
     * Mitarbeiter-ID beim Öffnen der Einstellungen (Rechte-Matrix). Fehlt der
     * Wert, gilt true — nur ein explizites false schaltet die Abfrage ab.
     * Unabhängig von `enabled` (der steuert nur die Aktionen im Raumplan).
     */
    settings?: boolean;
  };

  /** Gespeicherte Speisekarte-Konfiguration (Design + Inhalte). */
  speisekarteKonfiguration?: {
    design: {
      bgColor:      string;
      bgImage:      string | null;
      textColor:    string;
      accentColor:  string;
      fontFamilyKey: string;
    };
    sections: any[];
    /** Relativer Server-Pfad der zuletzt hochgeladenen Speisekarten-PDF (z.B. /uploads/attachments/…). */
    pdfPath?: string | null;
    /** Ursprünglicher Dateiname — für den Download-Dateinamen. */
    pdfName?: string | null;
  };

  /** Gutschein-Widget Design */
  gutscheinDesign?: GutscheinDesignSettings;

  /** Getränke-Reminder Einstellungen (tenant-weit) */
  getraenkeReminder?: { enabled: boolean; minutes: number };

  /**
   * Automatische Gast-Sperrung nach N No-Shows.
   * null / undefined = Funktion deaktiviert.
   */
  noShowAutoBlockThreshold?: number | null;

  /**
   * Ab wie vielen Reservierungen gilt ein Gast als VIP?
   * Standard: 5. Kann in Einstellungen → Kunden/CRM geändert werden.
   */
  vipThreshold?: number;

  /** Darstellung des Admin-Panels (light / dim / dark / system). In DB gespeichert. */
  themeMode?: ThemeMode;

  /** Gespeicherte Packages (Menü-Angebote, Events, Feiern …). */
  packages?: any[];

  /** Vom Admin frei konfigurierbare Mitarbeiter-Tags (z.B. Abteilung: Service, Koch, Bar). */
  mitarbeiterTags?: ConfigItem[];

  /**
   * JWT-Laufzeit in Sekunden. Steuert wie lange ein Admin eingeloggt bleibt.
   * Standard: 3600 (1 Stunde). Wird beim nächsten Login aktiv.
   */
  sessionTtlSeconds?: number;

  /** Stripe-Anbindung — nur Publishable Key (pk_live_… / pk_test_…). Secret Key bleibt auf dem Server. */
  stripeSettings?: {
    publishableKey: string;
  };

  /** E-Mail-Einstellungen (Aktivierung, Design, Inhalte, Social). */
  emailSettings?: {
    mailSettings?:  { key: string; enabled: boolean }[];
    reminderTime?:  '3min' | '2h' | '24h';
    language?:      'de' | 'en' | 'it';
    design?: {
      mode?:            'dark' | 'light';
      primaryColor?:    string;
      highlightColor?:  string;
      backgroundColor?: string;
      cardColor?:       string;
      borderRadius?:    number;
      fontFamily?:      string;
    };
    content?: Record<string, { footerText: string; infoText: string; signature: string }>;
    social?:  { instagram: string; facebook: string; tiktok: string };
    attachments?: { url: string; name: string; assignedMails: Record<string, boolean> }[];
    /** Foto, das in E-Mails als Header-Banner angezeigt wird. Relativer Pfad /uploads/… */
    headerImage?: string | null;
  };

  /**
   * Tischplan-Ansicht (Raum-Übersicht): Pan & Zoom aktiviert?
   * Standard: false (klassisches statisches Scrollen).
   */
  planPanEnabled?: boolean;

  /**
   * Automatisches Auschecken aller Gäste um 23:57 Uhr.
   * Betrifft nur Räume des jeweiligen Tenants.
   */
  autoCheckoutEnabled?: boolean;

  /**
   * Gäste-Bewertungs-Mail: X Zeit nach Reservierungsende automatisch verschickt.
   * Eigener Top-Level-Key (nicht in emailSettings), da die E-Mails-Seite
   * emailSettings beim Speichern komplett überschreibt (kein Deep-Merge).
   */
  guestReviewSettings?: {
    enabled: boolean;
    delay:   '2min' | '1h' | '4h' | '24h' | '3d';
  };

  /**
   * Automatische Rückgewinnungs-Mail ("Wir vermissen Sie") an Gäste, die
   * länger als inactiveWeeks nicht mehr da waren. cooldownWeeks verhindert,
   * dass derselbe Gast zu oft angeschrieben wird. Eigener Top-Level-Key aus
   * demselben Grund wie guestReviewSettings (s.o.) — der eigentliche E-Mail-
   * Text liegt trotzdem in emailSettings.content.guest_winback, damit
   * Design/Branding zentral aus der bestehenden Mail-Infrastruktur kommt.
   */
  guestWinbackSettings?: {
    enabled:        boolean;
    inactiveWeeks:  number;
    cooldownWeeks:  number;
  };

  /**
   * Kontodaten für den SEPA-Lastschrift-Einzug der Abo-Gebühr durch den
   * Plattform-Betreiber (Einstellungen → Allgemein). Getrennt von
   * `stripeSettings` — betrifft die eigene Abo-Rechnung des Restaurants
   * an uns, nicht Gast-Zahlungen im Widget.
   */
  bankDetails?: BankDetails;
}

export interface BankDetails {
  kontoinhaber: string;
  iban:         string;
  bic?:         string;
  /** SEPA-Lastschriftmandat erteilt? Voraussetzung für den automatischen Einzug. */
  sepaMandatErteilt: boolean;
  /** ISO-Datum, an dem das Mandat erteilt wurde — automatisch gesetzt, nicht editierbar. */
  sepaMandatDatum?:  string | null;
}

// ─── Widget-Functional-Typen ──────────────────────────────────────────────────

export interface WidgetFunctionalSettings {
  /** Zeitraster in Minuten (15 | 30 | 45 | 60 | 75 | 90 | 105). */
  intervall: number;
  /** Speisekarte im Widget anzeigen? */
  speisekarte: boolean;
  speisekarteType: 'url' | 'pdf';
  speisekarteUrl: string;
  speisekartePdfName: string;
  /**
   * Essenswünsche: Gäste können im Widget aus der digitalen Speisekarte
   * unverbindlich Gerichte mit Menge vormerken (keine Bestellung/Zahlung) —
   * Küchen-Übersicht im Raumplan. Benötigt das Add-on "Speisekarte".
   */
  essenswuensche: boolean;
  /**
   * Woher kommen die Gerichte für die Essenswünsche?
   *  - 'editor'       → Speisekarten-Editor (Standard)
   *  - 'eigene_liste' → separat gepflegte Liste, z. B. per PDF-Import (uiSettings.essenswuenscheKarte)
   */
  essenswuenscheQuelle: 'editor' | 'eigene_liste';
  /** Virtueller 360°-Rundgang im Widget anzeigen (Add-on "rundgang", Standpunkte unter Einstellungen → Rundgang). */
  virtualTour: boolean;
  /** Package-Buchung aktivieren? */
  packageBuchung: boolean;
  /** Buchungen zunächst als „ausstehend" anlegen? */
  ausstehendBestaetigung: boolean;
  ausstehendScope: 'immer' | 'tage';
  ausstehendDaten: string[];
  ausstehendUhrzeitAktiv: boolean;
  ausstehendUhrzeiten: { von: string; bis: string }[];
  /**
   * Reihenfolge & Online-Verfügbarkeit der Räume im Widget.
   * Leeres Array = alle Räume in natürlicher Reihenfolge verfügbar.
   * Räume die hier nicht auftauchen gelten als verfügbar (Rückwärtskompatibilität).
   */
  venueReihenfolge: { venueId: string; onlineVerfuegbar: boolean }[];
  /** Welche Räume sollen im Widget buchbar sein? */
  raumauswahl: boolean;
  raumauswahlAktiveIds: string[];
  /** Hinweistext über dem Formular. */
  hinweistext: boolean;
  hinweistextUeberschrift: string;
  hinweistextInhalt: string;
  hinweistextFooter: string;
  /** Welche Felder sind Pflicht im Buchungsformular? */
  pflichtfelder: string[];
  /** Ab dieser Personenzahl → Kontaktformular statt direkter Buchung. */
  maxPersonen: number;
  maxPersonenText: string;
  maxPersonenPhone: string;
  maxPersonenEmail: string;
  /** Kinderstühle */
  kinderStuehleAktiv: boolean;
  kinderStuehleGesamt: number;
  kinderStuehleOnline: number;
  /** Rollstuhl */
  rollstuhlAktiv: boolean;
  /** Hund */
  hundAktiv: boolean;
  /** Allergene-Abfrage im Widget */
  allergeneAktiv: boolean;
  /** Vorausbuchungszeitraum */
  vorausbuchungEinheit: 'tage' | 'monate';
  vorausbuchungWert: number;
  /** Mindestvorlaufzeit in Minuten */
  mindestvorlaufMinuten: number;
  /** Tischarten */
  tischartenAktiv: boolean;
  tischartenAktiveTypes: string[];
  /**
   * Modus, wie der Gast die Tisch-/Sitzplatzwahl im Widget vornimmt:
   *  - 'liste'  → Auswahl der Tischarten wie bisher (rund / eckig / lang)
   *  - 'plan'   → 1:1-Abbild des Restaurantplans, der Gast klickt einen Tisch an
   *
   * Wenn `tischartenAktiv` aus ist, weist das System automatisch einen passenden
   * Tisch zu (Personenzahl, Verfügbarkeit, Raum-Auswahl). Daher gibt es keinen
   * separaten „Auto"-Modus mehr.
   *
   * Die Liste der online buchbaren Räume kommt aus `raumauswahlAktiveIds`
   * (siehe Block „Raumauswahl"). Räume, die dort deaktiviert sind, sind
   * im Widget nicht buchbar (z. B. Terrasse nur für Walk-Ins).
   */
  tischartenAuswahlModus: 'liste' | 'plan';
  /** Online Änderungen */
  onlineAenderungen: boolean;
  onlineAenderungenMinuten: number;
  /** Online Stornierung */
  onlineStornierung: boolean;
  onlineStornierungMinuten: number;
  /** Anzahlungsbetrag in Cent (z. B. 1000 = 10,00 €). 0 = Backend-Default (10 €). */
  zahlungBetragCents: number;
  /** No-Show-Schutz: Karte hinterlegen ohne sofortige Abbuchung. */
  noShowSchutzAktiv: boolean;
  /**
   * 'always' (Default) — Anzahlung für JEDE Buchung, sobald noShowSchutzAktiv an ist.
   * 'risk_based' — pro Buchung wird serverseitig ein Risiko-Score berechnet
   * (Gast-Historie, Vorlaufzeit, Personenzahl); nur bei Score über
   * noShowRiskThreshold wird eine Karte verlangt.
   */
  noShowMode: 'always' | 'risk_based';
  /** Schwellenwert (0-100) ab dem im Modus 'risk_based' eine Anzahlung verlangt wird. */
  noShowRiskThreshold: number;
  /** Betrag in Cent der bei No-Show eingezogen wird. */
  noShowBetragCents: number;
  /** Text der im Widget unter dem Kreditkartenformular angezeigt wird. */
  noShowWidgetText: string;
  /** Warteliste */
  wartelisteAktiv: boolean;
  wartelisteMaxPlaetze: number;
  wartelisteKanal: 'email' | 'telefon' | 'beide';
  wartelisteAntwortStunden: number;
  wartelisteHinweis: string;
  /** Online-Zahlung im Widget */
  zahlungAktiv: boolean;
  /** Zahlung beim Buchen erzwingen (true) oder optional anbieten (false). */
  zahlungPflicht: boolean;
  zahlungsmethoden: {
    kreditkarte: boolean;
    sepa: boolean;
    vorkasse: boolean;
    bar: boolean;
  };
}

export const DEFAULT_WIDGET_FUNCTIONAL: WidgetFunctionalSettings = {
  intervall:                30,
  speisekarte:              false,
  speisekarteType:          'url',
  speisekarteUrl:           '',
  speisekartePdfName:       '',
  essenswuensche:           false,
  essenswuenscheQuelle:     'editor',
  virtualTour:              false,
  packageBuchung:           false,
  ausstehendBestaetigung:   false,
  ausstehendScope:          'immer',
  ausstehendDaten:          [],
  ausstehendUhrzeitAktiv:   false,
  ausstehendUhrzeiten:      [],
  venueReihenfolge:         [],
  raumauswahl:              false,
  raumauswahlAktiveIds:     [],
  hinweistext:              false,
  hinweistextUeberschrift:  '',
  hinweistextInhalt:        '',
  hinweistextFooter:        '',
  pflichtfelder:            ['name', 'partySize'],
  maxPersonen:              8,
  maxPersonenText:          'Für größere Gruppen bitten wir um Kontaktaufnahme.',
  maxPersonenPhone:         '',
  maxPersonenEmail:         '',
  kinderStuehleAktiv:       false,
  kinderStuehleGesamt:      4,
  kinderStuehleOnline:      2,
  rollstuhlAktiv:           false,
  hundAktiv:                false,
  allergeneAktiv:           false,
  vorausbuchungEinheit:     'monate',
  vorausbuchungWert:        12,
  mindestvorlaufMinuten:    60,
  tischartenAktiv:          false,
  tischartenAktiveTypes:    ['round', 'square', 'long'],
  tischartenAuswahlModus:   'liste',
  onlineAenderungen:        false,
  onlineAenderungenMinuten: 120,
  onlineStornierung:        false,
  onlineStornierungMinuten: 120,
  wartelisteAktiv:          false,
  wartelisteMaxPlaetze:     20,
  wartelisteKanal:          'email',
  wartelisteAntwortStunden: 24,
  wartelisteHinweis:        '',
  zahlungBetragCents:       0,
  zahlungAktiv:             false,
  noShowSchutzAktiv:        false,
  noShowMode:               'always',
  noShowRiskThreshold:      50,
  noShowBetragCents:        2000,
  noShowWidgetText:         'Kreditkarte wird nur bei Nicht-Erscheinen belastet.',
  zahlungPflicht:           false,
  zahlungsmethoden: {
    kreditkarte: false,
    sepa:        false,
    vorkasse:    false,
    bar:         false,
  },
};

export interface ReservationTimingSettings {
  /** Standard-Reservierungsdauer in Minuten (z. B. 120 = 2h). */
  defaultDurationMinutes: number;
  /**
   * Wenn true, wechselt der Status automatisch auf "expired", sobald
   * die Reservierungsdauer abgelaufen ist (Status zuvor: seated).
   */
  autoExpireEnabled: boolean;
  /** Clean-up-Zeit zwischen zwei Buchungen aktiv? */
  cleanupEnabled: boolean;
  /** Dauer der Clean-up-Zeit in Minuten (nur relevant wenn enabled). */
  cleanupMinutes: number;
}

export const DEFAULT_RESERVATION_TIMING: ReservationTimingSettings = {
  defaultDurationMinutes: 120,
  autoExpireEnabled:      true,
  cleanupEnabled:         false,
  cleanupMinutes:         15,
};

@Injectable({ providedIn: 'root' })
export class TenantSettingsService {
  private readonly http  = inject(HttpClient);
  private readonly theme = inject(ThemeService);
  private readonly url   = '/api/v1/admin/tenant/settings';

  /** Zentraler Snapshot — wird nach jedem load() und save() aktualisiert. */
  snapshot: TenantUiSettings = {};

  /** Public Key des Tenants — wird vom Backend beim GET mitgeliefert. */
  readonly publicKey = signal<string>('');

  load(): Observable<TenantUiSettings> {
    return this.http.get<TenantUiSettings>(this.url).pipe(
      tap(s => {
        this.snapshot = s;
        if (s._publicKey) this.publicKey.set(s._publicKey);
        if (s.themeMode)  this.theme.setMode(s.themeMode);
      }),
      catchError(() => of({} as TenantUiSettings))
    );
  }

  save(settings: TenantUiSettings): Observable<TenantUiSettings> {
    // _publicKey nie ans Backend schicken — ist read-only und serverseitig gesetzt.
    const { _publicKey, ...payload } = settings;
    return this.http.put<TenantUiSettings>(this.url, payload).pipe(
      tap(s => {
        this.snapshot = s;
        if (s._publicKey) this.publicKey.set(s._publicKey);
      }),
      catchError((err) => throwError(() => err))
    );
  }
}

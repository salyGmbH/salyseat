import { Injectable, inject, signal } from '@angular/core';
import { TenantSettingsService, TenantUiSettings } from './tenant-settings.service';
import { VerifiedStaff } from './staff.service';
import { ActingScope, ActingStaffService } from './acting-staff.service';

/**
 * Aktionen, bei denen die Mitarbeiter-ID-Abfrage konfigurierbar ist
 * (Einstellungen → Rechte). Bewusst nur Aktionen mit Außenwirkung auf Gast oder
 * Geld — nicht Einchecken/Abschließen o. Ä., das würde den Service ausbremsen.
 */
export type StaffIdAction =
  | 'reservation_create'
  | 'reservation_edit'
  | 'reservation_cancel'
  | 'reservation_no_show'
  | 'reservation_payment'
  | 'voucher_create'
  | 'voucher_redeem'
  | 'voucher_delete'
  | 'packages_save'
  | 'opening_hours_save'
  | 'shift_edit'
  | 'shift_swap';

export interface StaffIdActionMeta {
  key: StaffIdAction;
  label: string;
  description: string;
}

export interface StaffIdActionGroup {
  label: string;
  icon: string;
  actions: StaffIdActionMeta[];
}

export const STAFF_ID_ACTION_GROUPS: StaffIdActionGroup[] = [
  {
    label: 'Reservierungen',
    icon: 'event_seat',
    actions: [
      { key: 'reservation_create',  label: 'Reservierung anlegen',  description: 'Neue Reservierung oder Walk-in im Raumplan' },
      { key: 'reservation_edit',    label: 'Reservierung bearbeiten', description: 'Zeit, Tisch, Personen oder Gastdaten ändern' },
      { key: 'reservation_cancel',  label: 'Reservierung stornieren', description: 'Gast erhält ggf. eine Storno-Mail' },
      { key: 'reservation_no_show', label: 'Als No-Show markieren',   description: 'Zählt für die automatische Gast-Sperre' },
    ],
  },
  {
    label: 'Anzahlungen',
    icon: 'credit_card',
    actions: [
      { key: 'reservation_payment', label: 'Anzahlung einziehen / freigeben', description: 'Kartenbetrag bei Stripe einbehalten oder freigeben' },
    ],
  },
  {
    label: 'Gutscheine',
    icon: 'card_giftcard',
    actions: [
      { key: 'voucher_create', label: 'Gutschein erstellen', description: 'Gutschein manuell im Admin anlegen' },
      { key: 'voucher_redeem', label: 'Gutschein einlösen',  description: 'Betrag ganz oder teilweise einlösen' },
      { key: 'voucher_delete', label: 'Gutschein löschen',   description: 'Gutschein endgültig entfernen' },
    ],
  },
];

/**
 * Aktionen mit Rechteprüfung (Rechte-Matrix): hier fragt das System IMMER nach
 * der Mitarbeiter-ID — unabhängig von der Auswahl oben, denn ohne Person lässt
 * sich kein Recht prüfen. Deshalb stehen sie nicht mehr in der Auswahl.
 * Schichtplanung und Einstellungen merken sich die Person für den Seitenbesuch
 * (ActingStaffService), es wird also nicht bei jedem Klick gefragt.
 */
const ALWAYS_IDENTIFIED: Partial<Record<StaffIdAction, string>> = {
  shift_edit:         'Schichtplan bearbeiten',
  shift_swap:         'Tauschanfragen entscheiden',
  packages_save:      'Packages ändern',
  opening_hours_save: 'Öffnungszeiten & Sondertage ändern',
};

/**
 * Was bisher mit dem einen Schalter `staffIdCheck.enabled` abgefragt wurde —
 * gilt weiter, solange ein Tenant die neue Auswahl noch nie gespeichert hat.
 */
const LEGACY_ACTIONS: StaffIdAction[] = ['reservation_create', 'reservation_edit', 'reservation_cancel', 'reservation_no_show'];

export type StaffIdCheckSettings = NonNullable<TenantUiSettings['staffIdCheck']>;

/**
 * Mitarbeiter-ID beim Öffnen der Einstellungen? Spiegelt
 * StaffPermissionGuard::settingsIdentificationRequired() im Backend — nur ein
 * ausdrückliches false schaltet ab (Default: an, wie bisher).
 */
export function settingsIdRequired(cfg: TenantUiSettings['staffIdCheck']): boolean {
  return cfg?.settings !== false;
}

/** Einstellungs-Aktionen unter ALWAYS_IDENTIFIED — folgen dem Einstellungs-Schalter. */
const SETTINGS_ACTIONS: StaffIdAction[] = ['packages_save', 'opening_hours_save'];

/** Effektive Auswahl inkl. Fallback für Alt-Konfigurationen ohne `actions`. */
export function staffIdActionEnabled(cfg: TenantUiSettings['staffIdCheck'], action: StaffIdAction): boolean {
  // Packages/Öffnungszeiten gehören zu den Einstellungen: ist dort die ID
  // abgeschaltet, verlangt auch das Backend keine Person dafür (isWaived).
  if (SETTINGS_ACTIONS.includes(action)) return settingsIdRequired(cfg);
  if (action in ALWAYS_IDENTIFIED) return true;
  if (!cfg?.enabled) return false;
  if (!cfg.actions) return LEGACY_ACTIONS.includes(action);
  return !!cfg.actions[action];
}

export interface PerformedBy { employeeNumber: number; name: string; role: VerifiedStaff['role'] }

/**
 * Merkt sich den bestätigten Mitarbeiter für die Dauer eines Seitenbesuchs.
 * Die Seite erzeugt die Session als eigenes Feld (`new StaffIdSession()`) —
 * sie verschwindet automatisch mit der Komponente, d. h. beim Verlassen der
 * Seite; bei der Rückkehr wird wieder gefragt. Gedacht für Seiten mit vielen
 * Aktionen hintereinander (Schichtplanung), nicht für Einzelaktionen.
 */
export class StaffIdSession {
  readonly staff = signal<PerformedBy | null>(null);

  /** "Wechseln": nächste Aktion fragt wieder nach der Mitarbeiter-ID. */
  clear(): void {
    this.staff.set(null);
  }
}

/**
 * Zentrale Mitarbeiter-ID-Abfrage für alle Seiten. Die Seite ruft
 * `run(action, fn)` auf; ist die Abfrage für diese Aktion konfiguriert, öffnet
 * sich der globale Prompt (im Admin-Layout) und `fn` läuft erst nach Bestätigung
 * mit dem Mitarbeiter. Sonst läuft `fn` sofort (synchron) ohne Mitarbeiter.
 *
 * Rein zur Nachvollziehbarkeit (Audit-Trail) — keine Berechtigungsprüfung; das
 * Backend löst die Nummer selbst auf und protokolliert immer auch das Login-Konto.
 */
@Injectable({ providedIn: 'root' })
export class StaffIdCheckService {
  private readonly tenantSettings = inject(TenantSettingsService);
  private readonly acting         = inject(ActingStaffService);

  /** Offener Prompt (für den Host im Admin-Layout). */
  readonly prompt = signal<{ action: StaffIdAction | null; label: string } | null>(null);

  private pending: { fn: (p?: PerformedBy) => void; onCancel?: () => void; session?: StaffIdSession; scope: ActingScope | null } | null = null;

  /**
   * Person ausweisen (immer, ohne Konfiguration) und für den Bereich merken —
   * z. B. beim Betreten der Einstellungen. Ist für diesen Bereich schon jemand
   * angemeldet, läuft `fn` sofort mit dieser Person.
   */
  identify(label: string, scope: ActingScope, fn: (p: PerformedBy) => void, onCancel?: () => void): void {
    const current = this.acting.for(scope);
    if (current) { fn(current); return; }
    this.openPrompt(null, label, p => fn(p!), onCancel, undefined, scope);
  }

  /**
   * Immer neu fragen, ohne die Person zu merken — der Aufrufer entscheidet
   * (z. B. Einstellungsseite: erst Recht prüfen, dann anmelden). Bei Abbruch
   * bleibt eine bestehende Anmeldung unberührt.
   */
  ask(label: string, fn: (p: PerformedBy) => void, onCancel?: () => void): void {
    this.openPrompt(null, label, p => fn(p!), onCancel, undefined, null);
  }

  isRequired(action: StaffIdAction): boolean {
    return staffIdActionEnabled(this.tenantSettings.snapshot.staffIdCheck, action);
  }

  /**
   * @param session optional: bereits bestätigten Mitarbeiter der Seite wiederverwenden
   *                statt erneut zu fragen (siehe StaffIdSession).
   */
  run(action: StaffIdAction, fn: (performedBy?: PerformedBy) => void, onCancel?: () => void, session?: StaffIdSession): void {
    // Settings noch nie geladen (Seite direkt aufgerufen) → erst laden, dann
    // entscheiden. Sonst würde die Abfrage beim ersten Klick still übersprungen.
    if (Object.keys(this.tenantSettings.snapshot).length === 0) {
      this.tenantSettings.load().subscribe(() => this.decide(action, fn, onCancel, session));
      return;
    }
    this.decide(action, fn, onCancel, session);
  }

  private decide(action: StaffIdAction, fn: (p?: PerformedBy) => void, onCancel?: () => void, session?: StaffIdSession): void {
    if (!this.isRequired(action)) {
      fn(undefined);
      return;
    }
    // Rechte-Aktionen: auch die im Bereich bereits angemeldete Person gilt
    const scope: ActingScope | null = !(action in ALWAYS_IDENTIFIED) ? null
      : action.startsWith('shift_') ? 'shiftplan' : 'settings';
    const remembered = session?.staff() ?? (scope ? this.acting.for(scope) : null);
    if (remembered) {
      fn(remembered);
      return;
    }
    const meta = STAFF_ID_ACTION_GROUPS.flatMap(g => g.actions).find(a => a.key === action);
    this.openPrompt(action, ALWAYS_IDENTIFIED[action] ?? meta?.label ?? '', fn, onCancel, session, scope);
  }

  private openPrompt(action: StaffIdAction | null, label: string, fn: (p?: PerformedBy) => void, onCancel: (() => void) | undefined, session: StaffIdSession | undefined, scope: ActingScope | null): void {
    // Ein noch offener Prompt wird verworfen (z. B. Doppelklick) — dessen
    // Aktion gilt als abgebrochen, damit gesperrte Buttons wieder frei werden.
    this.pending?.onCancel?.();
    this.pending = { fn, onCancel, session, scope };
    this.prompt.set({ action, label });
  }

  confirm(staff: VerifiedStaff & { employeeNumber: number }): void {
    const p = this.pending;
    this.pending = null;
    this.prompt.set(null);
    const performedBy: PerformedBy = { employeeNumber: staff.employeeNumber, name: staff.name, role: staff.role };
    p?.session?.staff.set(performedBy);
    if (p?.scope) this.acting.set(performedBy, p.scope);
    p?.fn(performedBy);
  }

  cancel(): void {
    const p = this.pending;
    this.pending = null;
    this.prompt.set(null);
    p?.onCancel?.();
  }
}

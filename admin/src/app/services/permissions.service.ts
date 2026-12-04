import { Injectable, computed, inject, signal } from '@angular/core';
import { TenantSettingsService } from './tenant-settings.service';
import { EmployeeRole } from '../pages/einstellungen/mitarbeiter/mitarbeiter.component';

/**
 * Kategorie + einzelne Berechtigungs-Keys.
 * Der Key ist gleichzeitig der stabile Identifier fürs Backend.
 */
export interface PermissionDef {
  key: string;          // z.B. 'schichtplan.bearbeiten'
  category: string;     // sichtbare Gruppe
  categoryIcon: string; // Material-Icon-Name
  label: string;        // sichtbares Label
  description?: string;
  /** Nur Admin, nicht über die Matrix freigebbar (Zeile wird nur angezeigt). */
  adminOnly?: boolean;
}

/**
 * Nur Rechte, die auch wirklich durchgesetzt werden — im Backend
 * (StaffPermission / SettingsArea / #[RequiresStaffPermission]) und hier im
 * Frontend. Früher standen hier zusätzlich Reservierungen/Dokumente/Packages,
 * die nirgends geprüft wurden: ein Häkchen ohne Wirkung ist schlimmer als keins.
 */
export const PERMISSION_CATALOG: PermissionDef[] = [
  // Einstellungen
  { key: 'einstellungen.betrieb', category: 'rechte.cat_settings', categoryIcon: 'settings',
    label: 'rechte.perm_settings_ops', description: 'rechte.perm_settings_ops_desc' },
  { key: 'einstellungen.gaeste',  category: 'rechte.cat_settings', categoryIcon: 'settings',
    label: 'rechte.perm_settings_guests', description: 'rechte.perm_settings_guests_desc' },
  { key: 'einstellungen.konto',   category: 'rechte.cat_settings', categoryIcon: 'settings',
    label: 'rechte.perm_settings_account', description: 'rechte.perm_settings_account_desc' },
  { key: 'mitarbeiter.verwalten', category: 'rechte.cat_settings', categoryIcon: 'settings',
    label: 'rechte.perm_staff_manage', description: 'rechte.perm_staff_manage_desc', adminOnly: true },

  // Schichtplanung
  { key: 'schichtplan.bearbeiten',       category: 'rechte.cat_shiftplan', categoryIcon: 'calendar_month',
    label: 'rechte.perm_shift_edit', description: 'rechte.perm_shift_edit_desc' },
  { key: 'schichtplan.veroeffentlichen', category: 'rechte.cat_shiftplan', categoryIcon: 'calendar_month',
    label: 'rechte.perm_shift_publish', description: 'rechte.perm_shift_publish_desc' },

  // Zeiterfassung
  { key: 'zeiterfassung.alle_mitarbeiter', category: 'rechte.cat_zeiterfassung', categoryIcon: 'schedule',
    label: 'rechte.perm_ze_all', description: 'rechte.perm_ze_all_desc' },
  { key: 'zeiterfassung.korrigieren', category: 'rechte.cat_zeiterfassung', categoryIcon: 'schedule',
    label: 'rechte.perm_ze_correct', description: 'rechte.perm_ze_correct_desc' },
];

export type RolePermissionMap = Record<EmployeeRole, Record<string, boolean>>;

/** Muss mit StaffPermission::DEFAULTS im Backend übereinstimmen. */
const DEFAULT_MATRIX: RolePermissionMap = {
  admin: Object.fromEntries(PERMISSION_CATALOG.map(p => [p.key, true])),
  manager: {
    'einstellungen.betrieb':          true,
    'einstellungen.gaeste':           true,
    'einstellungen.konto':            false,
    'mitarbeiter.verwalten':          false,
    'schichtplan.bearbeiten':         true,
    'schichtplan.veroeffentlichen':   true,
    'zeiterfassung.alle_mitarbeiter': true,
    'zeiterfassung.korrigieren':      true,
  },
  staff: {
    'einstellungen.betrieb':          false,
    'einstellungen.gaeste':           false,
    'einstellungen.konto':            false,
    'mitarbeiter.verwalten':          false,
    'schichtplan.bearbeiten':         false,
    'schichtplan.veroeffentlichen':   false,
    'zeiterfassung.alle_mitarbeiter': false,
    'zeiterfassung.korrigieren':      false,
  },
};

/**
 * Zentraler Store für die Rollen-Berechtigungs-Matrix.
 *  - Admin hat IMMER alle Rechte (hart erzwungen in can()).
 *  - Matrix wird in den Tenant-Settings (Backend) persistiert.
 *  - UI liest/schreibt ausschließlich über diesen Service.
 */
@Injectable({ providedIn: 'root' })
export class PermissionsService {
  private readonly tenantSettings = inject(TenantSettingsService);
  private readonly _matrix        = signal<RolePermissionMap>(structuredClone(DEFAULT_MATRIX));

  readonly matrix  = computed(() => this._matrix());
  readonly catalog = PERMISSION_CATALOG;

  /** Gruppen-Ansicht für die UI. */
  readonly categories = computed(() => {
    const map = new Map<string, { category: string; icon: string; perms: PermissionDef[] }>();
    for (const p of PERMISSION_CATALOG) {
      if (!map.has(p.category)) {
        map.set(p.category, { category: p.category, icon: p.categoryIcon, perms: [] });
      }
      map.get(p.category)!.perms.push(p);
    }
    return [...map.values()];
  });

  constructor() {
    // Berechtigungen beim ersten Laden aus den Tenant-Settings lesen
    this.tenantSettings.load().subscribe(settings => {
      if (settings.permissions) this._matrix.set(this.merge(settings.permissions));
    });
  }

  /**
   * Gespeicherte Werte über die Defaults legen — nur Keys aus dem Katalog: alte,
   * entfernte Rechte (z. B. 'reservierungen.lesen') fallen beim nächsten
   * Speichern aus den Einstellungen heraus.
   */
  private merge(stored: Record<string, Record<string, boolean>>): RolePermissionMap {
    const merged = structuredClone(DEFAULT_MATRIX);
    for (const role of Object.keys(merged) as EmployeeRole[]) {
      for (const p of PERMISSION_CATALOG) {
        const v = stored[role]?.[p.key];
        if (typeof v === 'boolean' && !p.adminOnly) merged[role][p.key] = v;
      }
    }
    return merged;
  }

  /** Prüft ob eine Rolle eine Berechtigung hat. Admin immer true. */
  can(role: EmployeeRole, permissionKey: string): boolean {
    if (role === 'admin') return true;
    if (PERMISSION_CATALOG.find(p => p.key === permissionKey)?.adminOnly) return false;
    return !!this._matrix()[role]?.[permissionKey];
  }

  /** Toggle im UI — Admin-Spalte und Nur-Admin-Rechte sind readonly. */
  toggle(role: EmployeeRole, permissionKey: string): void {
    if (role === 'admin') return;
    if (PERMISSION_CATALOG.find(p => p.key === permissionKey)?.adminOnly) return;
    this._matrix.update(m => ({
      ...m,
      [role]: { ...m[role], [permissionKey]: !m[role]?.[permissionKey] },
    }));
  }

  /**
   * Alle Änderungen ins Backend speichern. `actingEmployeeNumber` stammt aus der
   * Mitarbeiter-ID-Abfrage (Rolle 'admin' bereits im Frontend verifiziert) — das
   * Backend prüft diese Nummer serverseitig erneut, bevor die Änderung greift.
   */
  save(actingEmployeeNumber: number): void {
    const settings = {
      ...this.tenantSettings.snapshot,
      permissions: this._matrix(),
      actingEmployeeNumber,
    };
    this.tenantSettings.save(settings).subscribe({
      error: () => console.warn('Berechtigungen-Sync fehlgeschlagen'),
    });
  }

  /** Reset auf Defaults. */
  resetToDefaults(): void {
    this._matrix.set(structuredClone(DEFAULT_MATRIX));
  }
}

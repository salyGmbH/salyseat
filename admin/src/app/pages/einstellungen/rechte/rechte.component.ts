import { Component, computed, inject, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { MatIconModule } from '@angular/material/icon';
import { TranslateModule } from '@ngx-translate/core';

import { PermissionsService } from '../../../services/permissions.service';
import { TenantSettingsService } from '../../../services/tenant-settings.service';
import { VerifiedStaff } from '../../../services/staff.service';
import { StaffIdPromptComponent } from '../../../shared/staff-id-prompt/staff-id-prompt.component';
import {
  STAFF_ID_ACTION_GROUPS, StaffIdAction, staffIdActionEnabled,
} from '../../../services/staff-id-check.service';
import {
  ROLE_META,
  EmployeeRole,
  RoleMeta
} from '../mitarbeiter/mitarbeiter.component';

@Component({
  selector: 'app-rechte',
  standalone: true,
  imports: [CommonModule, MatIconModule, TranslateModule, StaffIdPromptComponent],
  templateUrl: './rechte.component.html',
  styleUrl: './rechte.component.scss'
})
export class RechteComponent {
  private readonly permissions     = inject(PermissionsService);
  private readonly tenantSettings  = inject(TenantSettingsService);

  readonly categories = this.permissions.categories;

  readonly roles: RoleMeta[] = [ROLE_META.admin, ROLE_META.manager, ROLE_META.staff];

  /** Snapshot-Signal auf die Matrix, damit Template nach Toggle aktualisiert. */
  readonly matrix = this.permissions.matrix;

  /**
   * Freigeschaltet, sobald sich ein Mitarbeiter mit Rolle 'admin' per
   * Mitarbeiter-ID-Abfrage bestätigt hat (keine JWT-Rolle mehr relevant).
   */
  unlockedAs = signal<{ employeeNumber: number; name: string } | null>(null);
  readonly isAdmin = computed(() => this.unlockedAs() !== null);

  promptOpen = signal(false);

  saved = signal(false);
  infoOpen = signal(false);

  // ── Mitarbeiter-ID-Abfrage: wo soll abgefragt werden? ──────────────────
  readonly staffIdGroups = STAFF_ID_ACTION_GROUPS;
  readonly staffIdEnabled = signal(false);
  readonly staffIdActions = signal<Record<StaffIdAction, boolean>>(this.toActionMap(undefined));
  readonly staffIdSaving  = signal(false);
  readonly staffIdError   = signal<string | null>(null);
  readonly staffIdSaved   = signal(false);
  readonly staffIdActiveCount = computed(() => Object.values(this.staffIdActions()).filter(Boolean).length);
  /** Zuletzt gespeicherter Stand — Vergleichsbasis für "ungespeicherte Änderungen" / Verwerfen. */
  private readonly staffIdSavedState = signal<{ enabled: boolean; actions: Record<StaffIdAction, boolean> }>(
    { enabled: false, actions: this.toActionMap(undefined) },
  );
  readonly staffIdDirty = computed(() => {
    const saved = this.staffIdSavedState();
    return saved.enabled !== this.staffIdEnabled()
      || JSON.stringify(saved.actions) !== JSON.stringify(this.staffIdActions());
  });

  constructor() {
    this.tenantSettings.load().subscribe(s => this.applyStaffIdConfig(s.staffIdCheck));
  }

  /** Auswahl aus den Settings — Alt-Konfiguration (nur `enabled`) zeigt die bisher abgefragten Aktionen an. */
  private toActionMap(cfg: { enabled: boolean; actions?: Partial<Record<string, boolean>> } | undefined): Record<StaffIdAction, boolean> {
    const map = {} as Record<StaffIdAction, boolean>;
    for (const g of STAFF_ID_ACTION_GROUPS) {
      for (const a of g.actions) {
        // enabled: true erzwingen, damit die Auswahl auch bei ausgeschaltetem
        // Hauptschalter sichtbar bleibt (Hauptschalter und Auswahl sind getrennt).
        map[a.key] = staffIdActionEnabled({ enabled: true, actions: cfg?.actions }, a.key);
      }
    }
    return map;
  }

  private applyStaffIdConfig(cfg: { enabled: boolean; actions?: Partial<Record<string, boolean>> } | undefined): void {
    const actions = this.toActionMap(cfg);
    this.staffIdEnabled.set(!!cfg?.enabled);
    this.staffIdActions.set(actions);
    this.staffIdSavedState.set({ enabled: !!cfg?.enabled, actions: { ...actions } });
  }

  toggleInfo(): void { this.infoOpen.update(v => !v); }

  requestUnlock(): void {
    if (this.isAdmin()) return;
    this.promptOpen.set(true);
  }

  onStaffConfirmed(staff: VerifiedStaff & { employeeNumber: number }): void {
    this.promptOpen.set(false);
    this.unlockedAs.set({ employeeNumber: staff.employeeNumber, name: staff.name });
  }

  onStaffCancelled(): void {
    this.promptOpen.set(false);
  }

  isChecked(role: EmployeeRole, permKey: string): boolean {
    if (role === 'admin') return true;
    return !!this.matrix()[role]?.[permKey];
  }

  onToggle(role: EmployeeRole, permKey: string): void {
    if (!this.isAdmin()) return;       // nur freigeschalteter Admin darf ändern
    if (role === 'admin')  return;     // Admin-Spalte readonly
    this.permissions.toggle(role, permKey);
  }

  reset(): void {
    if (!this.isAdmin()) return;
    this.permissions.resetToDefaults();
  }

  save(): void {
    const unlocked = this.unlockedAs();
    if (!unlocked) return;
    this.permissions.save(unlocked.employeeNumber);
    this.saved.set(true);
    setTimeout(() => this.saved.set(false), 2000);
  }

  // Änderungen an der Auswahl wirken erst nach Klick auf "Speichern" (Entwurf),
  // nicht mehr sofort pro Klick — übersichtlicher, wenn mehrere Häkchen gesetzt werden.

  toggleStaffIdMaster(): void {
    if (!this.isAdmin()) { this.requestUnlock(); return; }
    this.staffIdEnabled.update(v => !v);
    this.staffIdError.set(null);
  }

  toggleStaffIdAction(key: StaffIdAction): void {
    if (!this.isAdmin()) { this.requestUnlock(); return; }
    if (!this.staffIdEnabled()) return;
    this.staffIdActions.update(a => ({ ...a, [key]: !a[key] }));
    this.staffIdError.set(null);
  }

  discardStaffIdChanges(): void {
    const saved = this.staffIdSavedState();
    this.staffIdEnabled.set(saved.enabled);
    this.staffIdActions.set({ ...saved.actions });
    this.staffIdError.set(null);
  }

  /**
   * Speichert die Auswahl. Nur entsperrt als Admin — das Backend prüft
   * actingEmployeeNumber erneut, sonst könnte jeder Mitarbeiter die Abfrage vor
   * dem Stornieren einfach abschalten. Bei Fehler bleibt der Entwurf stehen.
   */
  saveStaffIdChanges(): void {
    const unlocked = this.unlockedAs();
    if (!unlocked) {
      this.requestUnlock();
      return;
    }
    if (!this.staffIdDirty() || this.staffIdSaving()) return;

    const enabled = this.staffIdEnabled();
    const actions = { ...this.staffIdActions() };
    this.staffIdSaving.set(true);
    this.staffIdError.set(null);

    const settings = {
      ...this.tenantSettings.snapshot,
      staffIdCheck: { enabled, actions },
      actingEmployeeNumber: unlocked.employeeNumber,
    };
    this.tenantSettings.save(settings).subscribe({
      next: () => {
        this.staffIdSavedState.set({ enabled, actions });
        this.staffIdSaving.set(false);
        this.staffIdSaved.set(true);
        setTimeout(() => this.staffIdSaved.set(false), 2000);
      },
      error: err => {
        this.staffIdSaving.set(false);
        this.staffIdError.set(err?.error?.error ?? 'Speichern fehlgeschlagen.');
      },
    });
  }
}

import { TestBed } from '@angular/core/testing';
import { of } from 'rxjs';
import { PermissionsService } from './permissions.service';
import { TenantSettingsService } from './tenant-settings.service';
import { SettingsAccessNotice, canOpenSettingsPage, settingsAreaOf, settingsEntryGuard, settingsPageGuard } from './settings-access';
import { ActivatedRouteSnapshot, RouterStateSnapshot } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { ActingStaff, ActingStaffService } from './acting-staff.service';
import { StaffIdCheckService } from './staff-id-check.service';

describe('Einstellungen: Zugang nach Rechte-Matrix', () => {
  let permissions: PermissionsService;
  let stored: Record<string, Record<string, boolean>> | undefined;

  const lena:  ActingStaff = { employeeNumber: 2, name: 'Lena Vogel', role: 'staff' };
  const max:   ActingStaff = { employeeNumber: 3, name: 'Max',        role: 'manager' };
  const chefin: ActingStaff = { employeeNumber: 1, name: 'Chefin',    role: 'admin' };

  function setup(): void {
    TestBed.configureTestingModule({
      imports: [TranslateModule.forRoot()],
      providers: [{
        provide: TenantSettingsService,
        useValue: { load: () => of({ permissions: stored }), snapshot: { permissions: stored }, save: () => of({}) },
      }],
    });
    permissions = TestBed.inject(PermissionsService);
  }

  it('ordnet Seiten den drei Bereichen zu, Unbekanntes streng als Konto', () => {
    expect(settingsAreaOf('oeffnungszeiten')).toBe('einstellungen.betrieb');
    expect(settingsAreaOf('emails')).toBe('einstellungen.gaeste');
    expect(settingsAreaOf('kreditkarte')).toBe('einstellungen.konto');
    expect(settingsAreaOf('mitarbeiter')).toBe('mitarbeiter.verwalten');
    expect(settingsAreaOf('rechte')).toBeNull();
    expect(settingsAreaOf('')).toBeNull();
    expect(settingsAreaOf('neue-seite')).toBe('einstellungen.konto');
  });

  it('Standard: Staff nur Übersicht und Rechte (lesend), Manager ohne Konto, Admin alles', () => {
    stored = undefined;
    setup();
    expect(canOpenSettingsPage('', lena, permissions)).toBeTrue();
    expect(canOpenSettingsPage('rechte', lena, permissions)).toBeTrue();
    expect(canOpenSettingsPage('oeffnungszeiten', lena, permissions)).toBeFalse();

    expect(canOpenSettingsPage('oeffnungszeiten', max, permissions)).toBeTrue();
    expect(canOpenSettingsPage('widget', max, permissions)).toBeTrue();
    expect(canOpenSettingsPage('kreditkarte', max, permissions)).toBeFalse();
    expect(canOpenSettingsPage('mitarbeiter', max, permissions)).toBeFalse();

    expect(canOpenSettingsPage('kreditkarte', chefin, permissions)).toBeTrue();
    expect(canOpenSettingsPage('mitarbeiter', chefin, permissions)).toBeTrue();
  });

  it('ohne Person: Übersicht und Rechte offen, Bereichsseiten zu', () => {
    stored = undefined;
    setup();
    expect(canOpenSettingsPage('', null, permissions)).toBeTrue();
    expect(canOpenSettingsPage('rechte', null, permissions)).toBeTrue();
    expect(canOpenSettingsPage('oeffnungszeiten', null, permissions)).toBeFalse();
  });

  it('gespeicherte Matrix gilt; Nur-Admin-Rechte lassen sich nicht freigeben; alte Rechte fallen weg', () => {
    stored = {
      staff:   { 'einstellungen.betrieb': true, 'mitarbeiter.verwalten': true, 'reservierungen.lesen': true },
      manager: { 'einstellungen.gaeste': false },
    };
    setup();
    expect(canOpenSettingsPage('oeffnungszeiten', lena, permissions)).toBeTrue();
    expect(canOpenSettingsPage('mitarbeiter', lena, permissions)).toBeFalse();
    expect(canOpenSettingsPage('widget', max, permissions)).toBeFalse();
    expect(permissions.matrix().staff['reservierungen.lesen']).toBeUndefined();
  });
});

describe('Mitarbeiter-ID: Rechte-Aktionen', () => {
  it('fragt Schichtplan-Aktionen immer ab und merkt die Person für den Schichtplan', () => {
    TestBed.configureTestingModule({
      providers: [{ provide: TenantSettingsService, useValue: { load: () => of({}), snapshot: { staffIdCheck: { enabled: false } } } }],
    });
    const ids    = TestBed.inject(StaffIdCheckService);
    const acting = TestBed.inject(ActingStaffService);
    let ran: unknown = 'nicht gelaufen';

    ids.run('shift_edit', p => ran = p);
    expect(ran).toBe('nicht gelaufen');           // Prompt statt direkt
    expect(ids.prompt()).not.toBeNull();

    ids.confirm({ id: 'x', name: 'Max', role: 'manager', employeeNumber: 3 });
    expect(ran).toEqual({ employeeNumber: 3, name: 'Max', role: 'manager' });
    expect(acting.for('shiftplan')?.employeeNumber).toBe(3);
    expect(acting.for('settings')).toBeNull();   // gilt NICHT für die Einstellungen
  });

  it('Reservierungs-Aktionen bleiben vom Schalter abhängig', () => {
    TestBed.configureTestingModule({
      providers: [{ provide: TenantSettingsService, useValue: { load: () => of({}), snapshot: { staffIdCheck: { enabled: false } } } }],
    });
    const ids = TestBed.inject(StaffIdCheckService);
    let ran = false;
    ids.run('reservation_cancel', () => ran = true);
    expect(ran).toBeTrue();
    expect(ids.prompt()).toBeNull();
  });
});

describe('Einstellungen: einmal anmelden beim Betreten', () => {
  const route = (path: string) => ({ routeConfig: { path } } as unknown as ActivatedRouteSnapshot);
  const state = {} as RouterStateSnapshot;

  function setup() {
    TestBed.configureTestingModule({
      imports: [TranslateModule.forRoot()],
      providers: [{ provide: TenantSettingsService, useValue: { load: () => of({}), snapshot: {}, save: () => of({}) } }],
    });
    return {
      ids:    TestBed.inject(StaffIdCheckService),
      acting: TestBed.inject(ActingStaffService),
      notice: TestBed.inject(SettingsAccessNotice),
      enter:  () => TestBed.runInInjectionContext(() => settingsEntryGuard(route(''), state)) as Promise<unknown>,
      page:   (path: string) => TestBed.runInInjectionContext(() => settingsPageGuard(route(path), state)) as Promise<unknown>,
    };
  }

  /** Guards warten zuerst asynchron auf die Tenant-Einstellungen — danach ist die Abfrage offen. */
  const settle = () => new Promise(resolve => setTimeout(resolve));

  it('fragt beim Betreten einmal — danach öffnen erlaubte Seiten ohne neue Abfrage', async () => {
    const t = setup();
    const entered = t.enter();
    await settle();
    expect(t.ids.prompt()).not.toBeNull();
    t.ids.confirm({ id: 'm', name: 'Max', role: 'manager', employeeNumber: 3 });
    expect(await entered).toBeTrue();

    expect(await t.page('oeffnungszeiten')).toBeTrue();
    expect(await t.page('widget')).toBeTrue();
    expect(t.ids.prompt()).toBeNull();
  });

  it('Seite ohne Recht öffnet nicht und zeigt einen Hinweis', async () => {
    const t = setup();
    t.acting.set({ employeeNumber: 6, name: 'Aushilfe', role: 'staff' }, 'settings');
    expect(await t.page('oeffnungszeiten')).not.toBeTrue();
    expect(t.notice.message()).not.toBeNull();
    expect(await t.page('rechte')).toBeTrue();
  });

  it('eine Schichtplan-Anmeldung öffnet die Einstellungen nicht', async () => {
    const t = setup();
    t.acting.set({ employeeNumber: 5, name: 'Admin', role: 'admin' }, 'shiftplan');
    void t.enter();
    await settle();
    expect(t.ids.prompt()).not.toBeNull();
  });

  it('Abbrechen beim Betreten: keine Anmeldung', async () => {
    const t = setup();
    const entered = t.enter();
    await settle();
    t.ids.cancel();
    expect(await entered).not.toBeTrue();
    expect(t.acting.for('settings')).toBeNull();
  });
});

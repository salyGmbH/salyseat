import { Injectable, inject, signal } from '@angular/core';
import { CanActivateFn, Router } from '@angular/router';
import { TranslateService } from '@ngx-translate/core';
import { ActingStaff, ActingStaffService } from './acting-staff.service';
import { PermissionsService } from './permissions.service';
import { StaffIdCheckService, settingsIdRequired } from './staff-id-check.service';
import { TenantSettingsService } from './tenant-settings.service';

/**
 * Zugang zu den Einstellungen nach Rechte-Matrix.
 *
 * Beim Betreten der Einstellungen fragt das System EINMAL die Mitarbeiter-ID ab
 * (ohne Person lässt sich kein Recht prüfen, der Login ist ein geteiltes
 * Konto). Abschaltbar unter Rechte → dann gilt die Matrix für die Einstellungen
 * nicht, nur die Mitarbeiter-Seite fragt weiter (ALWAYS_PROTECTED_AREA). Die Person gilt für alle Einstellungsseiten, bis die
 * Einstellungen verlassen werden (EinstellungenComponent meldet dann ab); beim
 * nächsten Betreten wird wieder gefragt. Jede Seite gehört zu einem Bereich:
 * fehlt das Recht, ist die Kachel gesperrt und ein direkter Aufruf bleibt aus.
 *
 * Das ist nur die Anzeige — durchgesetzt wird im Backend (SettingsArea,
 * #[RequiresStaffPermission]). Bereichsnamen = Keys der Rechte-Matrix.
 */
export type SettingsArea = 'einstellungen.betrieb' | 'einstellungen.gaeste' | 'einstellungen.konto' | 'mitarbeiter.verwalten';

/** Seite (Pfad unter /einstellungen) → Bereich. Fehlt eine Seite, gilt Konto (streng). */
export const SETTINGS_PAGE_AREA: Record<string, SettingsArea | null> = {
  // Betrieb
  'oeffnungszeiten':        'einstellungen.betrieb',
  'reservierungen':         'einstellungen.betrieb',
  'status-kennzeichnungen': 'einstellungen.betrieb',
  'packages':               'einstellungen.betrieb',
  'restaurantplan':         'einstellungen.betrieb',
  // Gäste-Kommunikation
  'widget-einstellungen':   'einstellungen.gaeste',
  'widget':                 'einstellungen.gaeste',
  'emails':                 'einstellungen.gaeste',
  'speisekarte':            'einstellungen.gaeste',
  'rundgang':               'einstellungen.gaeste',
  'sprachen':               'einstellungen.gaeste',
  // Konto & Integrationen
  'kreditkarte':            'einstellungen.konto',
  'abo':                    'einstellungen.konto',
  'allgemein':              'einstellungen.konto',
  'login':                  'einstellungen.konto',
  'kalender-sync':          'einstellungen.konto',
  'pms-anbindung':          'einstellungen.konto',
  'kassen-anbindung':       'einstellungen.konto',
  'whatsapp-anbindung':     'einstellungen.konto',
  'integrationen':          'einstellungen.konto',
  'backup':                 'einstellungen.konto',
  'hotel-automatisch':      'einstellungen.konto',
  'statistiken':            'einstellungen.konto',
  // Nur Admin
  'mitarbeiter':            'mitarbeiter.verwalten',
  // Für alle Angemeldeten (Rechte: nur lesend, ändern nur Admin)
  'rechte':                 null,
};

/** Bereich → Beschriftung (wie in der Rechte-Matrix). */
const AREA_LABEL: Record<SettingsArea, string> = {
  'einstellungen.betrieb': 'rechte.perm_settings_ops',
  'einstellungen.gaeste':  'rechte.perm_settings_guests',
  'einstellungen.konto':   'rechte.perm_settings_account',
  'mitarbeiter.verwalten': 'rechte.perm_staff_manage',
};

export function settingsAreaOf(page: string): SettingsArea | null {
  if (page === '') return null; // Übersicht
  return page in SETTINGS_PAGE_AREA ? SETTINGS_PAGE_AREA[page] : 'einstellungen.konto';
}

/**
 * Bereich, der auch bei abgeschalteter Mitarbeiter-ID geschützt bleibt
 * (Einstellungen → Rechte): wer Mitarbeiter und ihre Nummern verwaltet, muss
 * sich weiter ausweisen. Die Rechte-Seite selbst ist ohnehin nur lesend, bis
 * sich ein Admin entsperrt.
 */
const ALWAYS_PROTECTED_AREA: SettingsArea = 'mitarbeiter.verwalten';

/**
 * Darf die Person diese Einstellungsseite öffnen? (ohne inject — auch aus Templates nutzbar)
 * @param idRequired Einstellungs-Schalter "Mitarbeiter-ID beim Öffnen" (settingsIdRequired()).
 *                   Aus → alle Bereiche außer Mitarbeiter ohne Person; das Backend
 *                   verzichtet dann ebenfalls auf die Prüfung (StaffPermissionGuard::isWaived).
 */
export function canOpenSettingsPage(page: string, person: ActingStaff | null, permissions: PermissionsService, idRequired = true): boolean {
  const area = settingsAreaOf(page);
  if (area === null) return true;
  if (!idRequired && area !== ALWAYS_PROTECTED_AREA) return true;
  return !!person && permissions.can(person.role, area);
}

/** Settings sicher geladen? (Guard kann vor jeder anderen Seite laufen, z. B. bei Direktaufruf) */
function withTenantSettings(settings: TenantSettingsService): Promise<void> {
  if (Object.keys(settings.snapshot).length > 0) return Promise.resolve();
  return new Promise(resolve => settings.load().subscribe({ next: () => resolve(), error: () => resolve() }));
}

/** Hinweis "keine Berechtigung" — angezeigt im Kopf der Einstellungen. */
@Injectable({ providedIn: 'root' })
export class SettingsAccessNotice {
  private readonly translate = inject(TranslateService);
  readonly message = signal<string | null>(null);
  private timer?: ReturnType<typeof setTimeout>;

  denied(person: ActingStaff, page: string): void {
    const area = settingsAreaOf(page);
    const what = area ? this.translate.instant(AREA_LABEL[area]) : page;
    this.message.set(this.translate.instant('settings.denied', { name: person.name, what }));
    clearTimeout(this.timer);
    this.timer = setTimeout(() => this.message.set(null), 7000);
  }

  clear(): void { this.message.set(null); }
}

/**
 * Einstellungen betreten: einmal Mitarbeiter-ID abfragen (Abbrechen → bleiben bzw. Dashboard).
 * Hat der Tenant die Abfrage für Einstellungen abgeschaltet (Rechte-Seite), geht
 * es ohne Abfrage hinein — nur die Mitarbeiter-Seite fragt dann noch (s. unten).
 */
export const settingsEntryGuard: CanActivateFn = async () => {
  const router   = inject(Router);
  const ids      = inject(StaffIdCheckService);
  const settings = inject(TenantSettingsService);
  const acting   = inject(ActingStaffService);

  await withTenantSettings(settings);
  if (!settingsIdRequired(settings.snapshot.staffIdCheck)) return true;

  return new Promise<boolean | ReturnType<Router['parseUrl']>>(resolve => {
    ids.identify('Einstellungen', 'settings', p => {
      // Als eigene Anmeldung der Einstellungen neu setzen (Kopie): War die Person
      // schon auf Bewertungen/Gutschein-Designer angemeldet, löscht deren
      // ngOnDestroy nur ihr eigenes Objekt — nicht diese Anmeldung.
      acting.set({ ...p }, 'settings');
      resolve(true);
    }, () => {
      // Direkt aufgerufen (keine vorige Seite) → Dashboard statt leerer Seite
      resolve(router.navigated ? false : router.parseUrl('/'));
    });
  });
};

/**
 * Einzelne Einstellungsseite: Recht des Bereichs prüfen. Normalerweise keine neue
 * Abfrage (Person kommt vom Betreten). Ist die ID für Einstellungen abgeschaltet
 * und noch niemand angemeldet, fragt die Mitarbeiter-Seite hier selbst nach —
 * die Person gilt danach wie gewohnt bis zum Verlassen der Einstellungen.
 */
export const settingsPageGuard: CanActivateFn = async route => {
  const page        = route.routeConfig?.path ?? '';
  const acting      = inject(ActingStaffService);
  const permissions = inject(PermissionsService);
  const notice      = inject(SettingsAccessNotice);
  const ids         = inject(StaffIdCheckService);
  const settings    = inject(TenantSettingsService);
  const router      = inject(Router);
  const deny        = () => router.navigated ? false : router.parseUrl('/einstellungen');

  await withTenantSettings(settings);
  const idRequired = settingsIdRequired(settings.snapshot.staffIdCheck);

  const person = acting.for('settings');
  if (canOpenSettingsPage(page, person, permissions, idRequired)) return true;

  if (!person && !idRequired) {
    return new Promise<boolean | ReturnType<Router['parseUrl']>>(resolve => {
      ids.identify('Mitarbeiter verwalten', 'settings', p => {
        if (canOpenSettingsPage(page, p, permissions, idRequired)) { resolve(true); return; }
        notice.denied(p, page);
        resolve(deny());
      }, () => resolve(deny()));
    });
  }

  if (person) notice.denied(person, page);
  return deny();
};

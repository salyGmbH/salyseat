import { Injectable, inject, signal } from '@angular/core';
import { HttpInterceptorFn } from '@angular/common/http';

export interface ActingStaff {
  employeeNumber: number;
  name: string;
  role: 'admin' | 'manager' | 'staff';
}

/**
 * Wer handelt gerade? — die per Mitarbeiter-ID ausgewiesene Person in Bereichen
 * mit Rechteprüfung (Einstellungen, Schichtplan).
 *
 * Der Login ist im Restaurant meist ein geteiltes Konto; Rechte hängen deshalb
 * an der Person, nicht am Login. Der Bereich setzt die Person beim Anmelden und
 * löscht sie beim Verlassen — sie gilt also nur für diesen Seitenbesuch.
 * Solange sie gesetzt ist, hängt actingStaffInterceptor ihre Nummer an jede
 * schreibende Admin-Anfrage; das Backend prüft damit die Rechte selbst
 * (StaffPermissionGuard) — das Frontend blendet nur aus, was eh abgelehnt würde.
 */
export type ActingScope = 'settings' | 'shiftplan';

@Injectable({ providedIn: 'root' })
export class ActingStaffService {
  readonly person = signal<ActingStaff | null>(null);
  /**
   * Für welchen Bereich die Anmeldung gilt. Beim Wechsel Schichtplan →
   * Einstellungen laufen die Guards der neuen Seite, BEVOR die alte zerstört
   * wird — ohne Bereich würde die Schichtplan-Anmeldung die Einstellungen öffnen.
   */
  readonly scope = signal<ActingScope | null>(null);

  set(p: ActingStaff, scope: ActingScope): void {
    this.person.set(p);
    this.scope.set(scope);
  }

  /** Person für genau diesen Bereich (sonst null). */
  for(scope: ActingScope): ActingStaff | null {
    return this.scope() === scope ? this.person() : null;
  }

  /**
   * Abmelden — nur, wenn die Anmeldung zu diesem Bereich gehört.
   * @param only optional: nur diese Anmeldung löschen. Für Seiten außerhalb der
   *             Einstellungen, die selbst im Bereich 'settings' anmelden
   *             (Bewertungen, Gutschein-Designer): Beim Wechsel von dort in die
   *             Einstellungen meldet settingsEntryGuard die Person an, BEVOR die
   *             alte Seite zerstört wird — ein blindes clear() im ngOnDestroy
   *             löschte genau diese frische Anmeldung, die Übersicht zeigte dann
   *             überall "Keine Berechtigung" (auch für den Admin).
   */
  clear(scope: ActingScope, only?: ActingStaff | null): void {
    if (this.scope() !== scope) return;
    if (only !== undefined && this.person() !== only) return;
    this.person.set(null);
    this.scope.set(null);
  }
}

/**
 * Hängt `acting_staff=<Nr.>` an schreibende Admin-Anfragen. Query-Parameter statt
 * eigenem Header: ein neuer Header bräuchte eine CORS-Freigabe in nginx.
 */
export const actingStaffInterceptor: HttpInterceptorFn = (req, next) => {
  const person = inject(ActingStaffService).person();
  if (!person || req.method === 'GET' || !req.url.includes('/api/v1/admin/') || req.params.has('acting_staff')) {
    return next(req);
  }
  return next(req.clone({ params: req.params.set('acting_staff', String(person.employeeNumber)) }));
};

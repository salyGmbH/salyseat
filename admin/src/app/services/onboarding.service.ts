import { Injectable, inject } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable, catchError, of } from 'rxjs';

export type OnboardingStepKey = 'opening_hours' | 'rooms_tables' | 'widget_design' | 'widget_embedded' | 'first_reservation';

/** Stand der Einrichtungs-Checkliste — wird serverseitig aus den echten Daten abgeleitet. */
export interface OnboardingStatus {
  steps: { key: OnboardingStepKey; done: boolean }[];
  doneCount: number;
  total: number;
  complete: boolean;
  dismissed: boolean;
  /** Checkliste wurde schon einmal unvollständig angezeigt (nur dann gibt es den Glückwunsch). */
  seenIncomplete: boolean;
  /** Nummer des Start-Admins zum Entsperren — nur solange er der einzige Mitarbeiter ist. */
  adminStaffNumber: number | null;
}

@Injectable({ providedIn: 'root' })
export class OnboardingService {
  private readonly http = inject(HttpClient);
  private readonly base = '/api/v1/admin/onboarding';

  /** Fehler → null (Checkliste ist reine Hilfe, darf das Dashboard nicht stören). */
  load(): Observable<OnboardingStatus | null> {
    return this.http.get<OnboardingStatus>(this.base).pipe(catchError(() => of(null)));
  }

  update(patch: { dismissed?: boolean; widgetEmbedded?: boolean }): Observable<OnboardingStatus> {
    return this.http.patch<OnboardingStatus>(this.base, patch);
  }
}

import { Injectable, inject } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable, catchError, of } from 'rxjs';

export type AnnouncementCategory = 'feature' | 'improvement' | 'info';

/** "What's new"-Eintrag der Plattform (gepflegt im Superadmin). */
export interface Announcement {
  id: string;
  title: string;
  body: string;
  category: AnnouncementCategory;
  /** Bild-URLs (max. 4), das erste ist das Titelbild. */
  images: string[];
  publishedAt: string | null;
  /** Vom eingeloggten User bereits als gelesen markiert (nur im Archiv relevant). */
  read: boolean;
}

@Injectable({ providedIn: 'root' })
export class AnnouncementsService {
  private readonly http = inject(HttpClient);
  private readonly base = '/api/v1/admin/announcements';

  /** Neuigkeiten, die der eingeloggte User noch nicht als gelesen markiert hat. Fehler → leer (reine Zusatzinfo). */
  list(): Observable<Announcement[]> {
    return this.http.get<Announcement[]>(this.base).pipe(catchError(() => of([])));
  }

  /** Archiv: alle veröffentlichten Neuigkeiten inkl. bereits gelesener (Flag "read"). */
  archive(): Observable<Announcement[]> {
    return this.http.get<Announcement[]>(this.base, { params: { all: '1' } });
  }

  dismiss(id: string): Observable<unknown> {
    return this.http.post(`${this.base}/${id}/dismiss`, {});
  }

  /** Gelesen-Markierung zurücknehmen → Eintrag erscheint wieder im Dashboard. */
  undismiss(id: string): Observable<unknown> {
    return this.http.delete(`${this.base}/${id}/dismiss`);
  }
}

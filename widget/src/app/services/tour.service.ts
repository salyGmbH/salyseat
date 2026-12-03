import { Injectable, inject } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable, catchError, map, of, shareReplay } from 'rxjs';
import { environment } from '../../environments/environment';
import { TourViewerScene } from '../shared/components/tour-viewer/tour-viewer.component';

export interface TourVenue {
  venueId: string;
  venueName: string;
  scenes: TourViewerScene[];
}

/** Virtueller 360°-Rundgang — wird erst geladen, wenn der Gast ihn öffnet. */
@Injectable({ providedIn: 'root' })
export class TourService {
  private readonly http = inject(HttpClient);
  private cache?: { key: string; data$: Observable<TourVenue[]> };

  load(publicKey: string): Observable<TourVenue[]> {
    if (this.cache?.key !== publicKey) {
      this.cache = {
        key: publicKey,
        data$: this.http.get<{ venues: TourVenue[] }>(`${environment.apiUrl}/widget/tour/${encodeURIComponent(publicKey)}`).pipe(
          map(res => res.venues ?? []),
          // Fehler nicht cachen: beim nächsten Öffnen erneut versuchen
          catchError(() => { this.cache = undefined; return of([]); }),
          shareReplay(1),
        ),
      };
    }
    return this.cache.data$;
  }
}

import { Injectable, inject } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable } from 'rxjs';
import { environment } from '../../environments/environment';

@Injectable({ providedIn: 'root' })
export class GuestUnsubscribeService {
  private readonly http = inject(HttpClient);
  private readonly base = `${environment.apiUrl}/widget/guests`;

  confirm(guestId: string, sig: string): Observable<{ ok: boolean; guestName: string }> {
    return this.http.post<{ ok: boolean; guestName: string }>(`${this.base}/${guestId}/unsubscribe?sig=${encodeURIComponent(sig)}`, {});
  }
}

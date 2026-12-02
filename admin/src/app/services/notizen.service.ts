import { Injectable, inject } from '@angular/core';
import { HttpClient, HttpParams } from '@angular/common/http';
import { Observable } from 'rxjs';

export interface NotizCreatedBy {
  name: string;
  employeeNumber: number | null;
}

export interface Notiz {
  id: string;
  date: string;
  time: string | null;
  title: string;
  text: string;
  color: 'default' | 'warn' | 'success' | 'info';
  done: boolean;
  createdBy: NotizCreatedBy | null;
  createdAt: string;
}

/** Antwort von GET /notizen/dates — beide Listen sind "YYYY-MM-DD",
 *  aufsteigend. `open` ist eine Teilmenge von `all`. */
export interface NotizDates {
  all: string[];
  open: string[];
}

export interface CreateNotizDto {
  date: string;
  time?: string | null;
  title: string;
  text?: string;
  color?: Notiz['color'];
}

@Injectable({ providedIn: 'root' })
export class NotizenService {
  private readonly http = inject(HttpClient);
  private readonly base = '/api/v1/admin/notizen';

  /**
   * Ohne Argumente: der komplette Bestand des Tenants. Den braucht die
   * Notizenseite, weil ihr Kalender jeden Tag mit Notizen markiert — auch in
   * Monaten, die gerade nicht in der Liste stehen.
   *
   * Mit `from`/`to` (beide inklusive, "YYYY-MM-DD") nur dieser Zeitraum. Das
   * Float-Panel nutzt das: es lädt nach jeder Änderung neu und interessiert
   * sich ausschließlich für den laufenden Tag.
   */
  getAll(from?: string, to?: string): Observable<Notiz[]> {
    let params = new HttpParams();
    if (from) params = params.set('from', from);
    if (to)   params = params.set('to', to);

    return this.http.get<Notiz[]>(this.base, { params });
  }

  /**
   * Nur die Tage, an denen eine Notiz liegt — für die Punkte im Kalender der
   * Notizenseite. Die Liste selbst lädt nur noch den aktiven Zeitraum; ohne
   * diesen Aufruf wären die Monate daneben unmarkiert, und mit einem vollen
   * `getAll()` wäre genau die Datenmenge zurück, die der Zeitraum einspart.
   *
   * `open` ist die Teilmenge mit mindestens einer unerledigten Notiz. Der
   * Kalender färbt daraus die vergangenen Tage rot.
   */
  getDates(): Observable<NotizDates> {
    return this.http.get<NotizDates>(`${this.base}/dates`);
  }

  create(dto: CreateNotizDto): Observable<Notiz> {
    return this.http.post<Notiz>(this.base, dto);
  }

  update(id: string, dto: Partial<CreateNotizDto>): Observable<Notiz> {
    return this.http.patch<Notiz>(`${this.base}/${id}`, dto);
  }

  /** Setzt den Erledigt-Status auf einen konkreten Wert. Bewusst kein Toggle:
   *  so bleibt ein wiederholter Request folgenlos, statt die Änderung
   *  zurückzudrehen. */
  setDone(id: string, done: boolean): Observable<Notiz> {
    return this.http.patch<Notiz>(`${this.base}/${id}/done`, { done });
  }

  delete(id: string): Observable<{ ok: boolean }> {
    return this.http.delete<{ ok: boolean }>(`${this.base}/${id}`);
  }
}

import { Injectable, inject } from '@angular/core';
import { HttpClient } from '@angular/common/http';

export type AnnouncementCategory = 'feature' | 'improvement' | 'info';

export interface Announcement {
  id: string;
  title: string;
  body: string;
  category: AnnouncementCategory;
  /** Bild-URLs (max. 4) in Anzeigereihenfolge. */
  images: string[];
  published: boolean;
  publishedAt: string | null;
  createdAt: string;
  updatedAt: string;
}

export interface AnnouncementDto {
  title: string;
  body: string;
  category: AnnouncementCategory;
  images: string[];
  published: boolean;
}

/** "What's new"-Einträge — erscheinen veröffentlicht im Dashboard aller aktiven Kunden. */
@Injectable({ providedIn: 'root' })
export class AnnouncementsService {
  private readonly http = inject(HttpClient);
  private readonly base = '/api/v1/superadmin/announcements';

  list() {
    return this.http.get<Announcement[]>(this.base);
  }

  create(dto: AnnouncementDto) {
    return this.http.post<Announcement>(this.base, dto);
  }

  update(id: string, dto: Partial<AnnouncementDto>) {
    return this.http.patch<Announcement>(`${this.base}/${id}`, dto);
  }

  /** Lädt ein Bild hoch → URL; zugeordnet wird es erst beim Speichern (images). */
  uploadImage(file: File) {
    const form = new FormData();
    form.append('image', file);
    return this.http.post<{ url: string }>(`${this.base}/images`, form);
  }

  delete(id: string) {
    return this.http.delete<{ ok: boolean }>(`${this.base}/${id}`);
  }
}

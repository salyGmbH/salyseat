import { Injectable, inject } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable } from 'rxjs';

/** Gericht der eigenen Liste (gleiches Format wie im Speisekarten-Editor). */
export interface PreorderMenuDish {
  id?: string;
  name: string;
  description: string;
  price: string;
  allergene: string[];
}

export interface PreorderMenuSection {
  id?: string;
  title: string;
  gerichte: PreorderMenuDish[];
}

export interface PreorderMenuState {
  source: 'editor' | 'eigene_liste';
  sections: PreorderMenuSection[];
  updatedAt: string | null;
  /** false = OCR-Werkzeuge (Poppler/Tesseract) fehlen auf dem Server → nur manuelle Erfassung. */
  importAvailable: boolean;
}

/**
 * Eigene Gerichteliste für die Essenswünsche (für Restaurants mit eigener PDF-Speisekarte).
 * import() speichert NICHTS — es liefert nur einen Vorschlag zum Prüfen.
 */
@Injectable({ providedIn: 'root' })
export class PreorderMenuService {
  private readonly http = inject(HttpClient);
  private readonly base = '/api/v1/admin/preorder-menu';

  load(): Observable<PreorderMenuState> {
    return this.http.get<PreorderMenuState>(this.base);
  }

  import(file: File): Observable<{ sections: PreorderMenuSection[] }> {
    const form = new FormData();
    form.append('file', file);
    return this.http.post<{ sections: PreorderMenuSection[] }>(`${this.base}/import`, form);
  }

  save(sections: PreorderMenuSection[]): Observable<{ sections: PreorderMenuSection[]; updatedAt: string }> {
    return this.http.put<{ sections: PreorderMenuSection[]; updatedAt: string }>(this.base, { sections });
  }
}

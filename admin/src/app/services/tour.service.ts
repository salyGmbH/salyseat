import { Injectable, inject } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable } from 'rxjs';
import { TourViewerScene } from '../shared/tour-viewer/tour-viewer.component';

/** Standpunkt des virtuellen Rundgangs (Admin-Sicht). */
export interface TourScene extends TourViewerScene {
  venueId: string;
  position: number;
}

export type TourSceneUpdate = Partial<Pick<TourScene, 'name' | 'initialYaw' | 'initialPitch' | 'links' | 'tableMarkers' | 'isStart'>>;

@Injectable({ providedIn: 'root' })
export class TourService {
  private readonly http = inject(HttpClient);
  private readonly base = '/api/v1/admin/tour';

  list(venueId: string): Observable<TourScene[]> {
    return this.http.get<TourScene[]>(`${this.base}/venues/${venueId}/scenes`);
  }

  /** Panorama + Vorschau werden vorher im Browser erzeugt (siehe prepareTourImages). */
  create(venueId: string, name: string, image: Blob, preview: Blob): Observable<TourScene> {
    const form = new FormData();
    form.append('name', name);
    form.append('image', image, 'panorama.jpg');
    form.append('preview', preview, 'preview.jpg');
    return this.http.post<TourScene>(`${this.base}/venues/${venueId}/scenes`, form);
  }

  /** Antwortet mit allen Standpunkten des Raums (ein Start-Wechsel betrifft mehrere). */
  update(id: string, patch: TourSceneUpdate): Observable<TourScene[]> {
    return this.http.patch<TourScene[]>(`${this.base}/scenes/${id}`, patch);
  }

  reorder(venueId: string, ids: string[]): Observable<TourScene[]> {
    return this.http.put<TourScene[]>(`${this.base}/venues/${venueId}/order`, { ids });
  }

  delete(id: string): Observable<TourScene[]> {
    return this.http.delete<TourScene[]>(`${this.base}/scenes/${id}`);
  }
}

/** Maximale Panorama-Breite nach dem Verkleinern. 5632 × 2816 ≈ 15,9 MP — knapp
 *  unter dem Canvas-Limit von iOS/iPadOS-Safari (16,7 MP), und für Handys im
 *  Widget (WebGL-Texturen) mehr als genug. */
const MAX_PANORAMA_WIDTH = 5632;
const PREVIEW_WIDTH      = 640;

export interface PreparedTourImages {
  image: Blob;
  preview: Blob;
  width: number;
  height: number;
}

/**
 * Bereitet ein 360°-Foto im Browser auf: Seitenverhältnis prüfen, auf
 * MAX_PANORAMA_WIDTH verkleinern, als JPEG neu kodieren (entfernt EXIF inkl.
 * GPS-Standort der Kamera) und eine kleine Vorschau erzeugen. Der Server hat
 * keine Bildbearbeitung — er prüft nur noch.
 *
 * @throws Error mit deutscher, anzeigbarer Meldung
 */
export async function prepareTourImages(file: File): Promise<PreparedTourImages> {
  if (!/^image\/(jpeg|webp|png)$/.test(file.type)) {
    throw new Error('Bitte ein JPEG-, PNG- oder WebP-Foto auswählen.');
  }

  let bitmap: ImageBitmap;
  try {
    bitmap = await createImageBitmap(file);
  } catch {
    throw new Error('Das Foto konnte nicht gelesen werden.');
  }

  try {
    const ratio = bitmap.width / bitmap.height;
    if (Math.abs(ratio - 2) > 0.06) {
      throw new Error('Das ist kein 360°-Foto: Ein Rundum-Panorama ist doppelt so breit wie hoch (2:1). Bitte das Foto direkt aus der App der 360°-Kamera exportieren.');
    }
    if (bitmap.width < 2000) {
      throw new Error('Das Foto ist zu klein (mindestens 2000 Pixel breit). Bitte in voller Auflösung exportieren.');
    }

    const width  = Math.min(bitmap.width, MAX_PANORAMA_WIDTH);
    const height = Math.round(width / 2);
    const image   = await drawToJpeg(bitmap, width, height, 0.86);
    const preview = await drawToJpeg(bitmap, PREVIEW_WIDTH, PREVIEW_WIDTH / 2, 0.75);

    if (image.size > 20 * 1024 * 1024) {
      throw new Error('Das Foto ist auch nach dem Verkleinern noch zu groß.');
    }

    return { image, preview, width, height };
  } finally {
    bitmap.close();
  }
}

function drawToJpeg(source: ImageBitmap, width: number, height: number, quality: number): Promise<Blob> {
  const canvas = document.createElement('canvas');
  canvas.width = width;
  canvas.height = height;
  const ctx = canvas.getContext('2d');
  if (!ctx) {
    return Promise.reject(new Error('Dein Browser kann das Foto nicht verarbeiten.'));
  }
  ctx.imageSmoothingQuality = 'high';
  ctx.drawImage(source, 0, 0, width, height);

  return new Promise((resolve, reject) => {
    canvas.toBlob(
      blob => {
        // Canvas freigeben — bei 16 MP sind das ~64 MB Grafikspeicher.
        canvas.width = canvas.height = 0;
        blob ? resolve(blob) : reject(new Error('Das Foto konnte nicht umgewandelt werden.'));
      },
      'image/jpeg',
      quality,
    );
  });
}

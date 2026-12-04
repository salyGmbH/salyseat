import { Injectable, inject } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable } from 'rxjs';

/** Angezeigter Stand — Secrets kommen nie im Klartext zurück (PosCredentials::masked()). */
export interface PosConfig {
  provider: string | null;
  accountName?: string;
  accountPasswordSet?: boolean;
  apiKeySet?: boolean;
  /** Letzte 4 Zeichen des hinterlegten API-Keys, z. B. "…a1b2" */
  apiKeyHint?: string | null;
  complete: boolean;
}

/**
 * Speichern: Secrets nur mitschicken, wenn sie neu eingegeben wurden —
 * fehlt das Feld, behält das Backend den bisherigen Wert.
 */
export interface PosConfigInput {
  provider: string;
  accountName?: string;
  accountPassword?: string;
  apiKey?: string;
}

/** Stand des Hintergrund-Abrufs (app:pos:sync). */
export interface PosSyncStatus {
  lastSuccessAt: string | null;
  lastAttemptAt: string | null;
  nextSyncAt: string | null;
  failures: number;
  lastError: string | null;
  /** Zugangsdaten abgelehnt — Abruf ruht, bis neu gespeichert oder erfolgreich getestet. */
  paused: boolean;
  receiptCount: number;
}

export interface PosTestResult {
  ok: boolean;
  auth?: boolean;
  error?: string;
}

@Injectable({ providedIn: 'root' })
export class PosService {
  private readonly http = inject(HttpClient);
  private readonly base = '/api/v1/admin/pos';

  getConfig(): Observable<PosConfig> {
    return this.http.get<PosConfig>(`${this.base}/config`);
  }

  saveConfig(input: PosConfigInput): Observable<PosConfig> {
    return this.http.put<PosConfig>(`${this.base}/config`, input);
  }

  /** Ein lesender Minimal-Abruf bei der Kasse (serverseitig rate-limitiert). */
  test(): Observable<PosTestResult> {
    return this.http.post<PosTestResult>(`${this.base}/test`, {});
  }

  status(): Observable<PosSyncStatus> {
    return this.http.get<PosSyncStatus>(`${this.base}/status`);
  }
}

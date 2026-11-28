export interface LoginRequest {
  email: string;
  password: string;
}

export type Plan = 'tisch' | 'menu' | 'maitre';

export interface AuthUser {
  email: string;
  roles: string[];
  tenantId: string | null;
  plan: Plan;
  addons: string[];
  /** Read-only, vom Superadmin gepflegt — für die Kostenübersicht auf Einstellungen → Abo. */
  contractDuration: 'monthly' | 'yearly' | '2yearly' | null;
  /** Nächste rechnerische Fälligkeit (ISO-Datum) — kein Bezug zu einer echten Rechnungs-Engine, siehe Backend. */
  nextDueDate: string | null;
}

export interface LoginResponse {
  token: string;
  expiresIn: number;
  inactivityTtlSeconds: number;
  user: AuthUser;
}

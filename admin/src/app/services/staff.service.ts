import { Injectable, inject } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable } from 'rxjs';

export interface StaffMember {
  id: string;
  employee_number: number;
  name: string;
  email: string | null;
  role: 'admin' | 'manager' | 'staff';
  active: boolean;
  /** Zugewiesene Tag-Keys (z.B. Abteilung) — Definition (Label/Farbe) kommt aus den Tenant-Settings. */
  tags: string[];
  created_at: string;
}

export interface CreateStaffDto {
  name: string;
  email?: string;
  role: 'admin' | 'manager' | 'staff';
  tags?: string[];
}

export interface UpdateStaffDto {
  name?: string;
  email?: string | null;
  role?: 'admin' | 'manager' | 'staff';
  active?: boolean;
  tags?: string[];
}

export interface VerifiedStaff {
  id: string;
  name: string;
  role: 'admin' | 'manager' | 'staff';
}

@Injectable({ providedIn: 'root' })
export class StaffService {
  private readonly http = inject(HttpClient);
  private readonly base = '/api/v1/admin/staff';

  list(): Observable<StaffMember[]> {
    return this.http.get<StaffMember[]>(this.base);
  }

  /** Löst eine Mitarbeiter-Nummer auf (Mitarbeiter-ID-Abfrage) — reine Anzeige/UX, keine Autorisierung. */
  verify(employeeNumber: number): Observable<VerifiedStaff> {
    return this.http.post<VerifiedStaff>(`${this.base}/verify`, { employeeNumber });
  }

  /**
   * Nummer des Start-Admins für den Entsperren-Dialog — nur solange er der einzige
   * Mitarbeiter ist, sonst null (Backend: BootstrapAdminNumberQuery).
   */
  unlockHint(): Observable<{ employeeNumber: number | null }> {
    return this.http.get<{ employeeNumber: number | null }>(`${this.base}/unlock-hint`);
  }

  create(dto: CreateStaffDto, actingEmployeeNumber: number): Observable<StaffMember> {
    return this.http.post<StaffMember>(this.base, { ...dto, actingEmployeeNumber });
  }

  update(id: string, dto: UpdateStaffDto, actingEmployeeNumber: number): Observable<StaffMember> {
    return this.http.patch<StaffMember>(`${this.base}/${id}`, { ...dto, actingEmployeeNumber });
  }

  delete(id: string, actingEmployeeNumber: number): Observable<{ ok: boolean }> {
    return this.http.delete<{ ok: boolean }>(`${this.base}/${id}`, { body: { actingEmployeeNumber } });
  }
}

import { Injectable, signal } from '@angular/core';

@Injectable({ providedIn: 'root' })
export class LayoutService {
  mobileOpen = signal(false);

  openMobile() { this.mobileOpen.set(true); }
  closeMobile() { this.mobileOpen.set(false); }
  toggleMobile() { this.mobileOpen.update(v => !v); }

  // ─── Reservierungs-Panel ein-/ausgeklappt (raum-detail) ─────────────────
  // Zentral im LayoutService, damit der Zustand beim Verlassen und erneuten
  // Öffnen der Raumansicht erhalten bleibt. Der Griff dafür sitzt direkt am
  // Panel (raum-detail.component.html, .res-panel__handle).
  resPanelCollapsed = signal(false);

  toggleResPanel() { this.resPanelCollapsed.update(v => !v); }
}

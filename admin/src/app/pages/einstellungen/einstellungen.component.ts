import { Component, OnDestroy, inject } from '@angular/core';
import { CommonModule } from '@angular/common';
import { MatIconModule } from '@angular/material/icon';
import { Router, RouterLink, RouterOutlet } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';
import { PageHeaderComponent } from '../../shared/page-header/page-header.component';
import { ActingStaffService } from '../../services/acting-staff.service';
import { StaffIdCheckService, settingsIdRequired } from '../../services/staff-id-check.service';
import { TenantSettingsService } from '../../services/tenant-settings.service';
import { PermissionsService } from '../../services/permissions.service';
import { SettingsAccessNotice, canOpenSettingsPage } from '../../services/settings-access';

@Component({
  selector: 'app-einstellungen',
  standalone: true,
  imports: [CommonModule, MatIconModule, RouterLink, PageHeaderComponent, RouterOutlet, TranslateModule],
  templateUrl: './einstellungen.component.html',
  styleUrl: './einstellungen.component.scss'
})
export class EinstellungenComponent implements OnDestroy {
  // Die sichtbare Liste lebt in der Overview-Komponente;
  // diese Wrapper-Komponente rendert nur Header + <router-outlet>.

  private readonly acting      = inject(ActingStaffService);
  private readonly ids         = inject(StaffIdCheckService);
  private readonly router      = inject(Router);
  private readonly permissions = inject(PermissionsService);
  private readonly tenantSettings = inject(TenantSettingsService);
  readonly notice              = inject(SettingsAccessNotice);

  /** Beim Betreten angemeldet (settingsEntryGuard) — gilt bis zum Verlassen der Einstellungen. */
  readonly person = () => this.acting.for('settings');

  private currentPage(): string {
    return this.router.url.split(/[?#]/)[0].replace(/^\/einstellungen\/?/, '').split('/')[0];
  }

  /**
   * Andere Person. Darf sie die aktuelle Seite nicht öffnen, geht es zur
   * Übersicht; Abbrechen lässt die bisherige Anmeldung stehen.
   */
  switchPerson(): void {
    const page = this.currentPage();
    const idRequired = settingsIdRequired(this.tenantSettings.snapshot.staffIdCheck);
    this.ids.ask('Einstellungen', p => {
      if (canOpenSettingsPage(page, p, this.permissions, idRequired)) {
        this.notice.clear();
        this.acting.set(p, 'settings');
      } else {
        this.notice.denied(p, page);
        this.acting.set(p, 'settings');
        this.router.navigateByUrl('/einstellungen');
      }
    });
  }

  ngOnDestroy(): void {
    // Einstellungen verlassen → abmelden; beim nächsten Betreten wird wieder gefragt.
    this.acting.clear('settings');
    this.notice.clear();
  }
}

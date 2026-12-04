import { Component, inject } from '@angular/core';
import { CommonModule } from '@angular/common';
import { RouterLink } from '@angular/router';
import { MatIconModule } from '@angular/material/icon';
import { TranslateModule } from '@ngx-translate/core';
import { PlanFeature, PlanService } from '../../../services/plan.service';
import { ActingStaffService } from '../../../services/acting-staff.service';
import { PermissionsService } from '../../../services/permissions.service';
import { canOpenSettingsPage } from '../../../services/settings-access';
import { settingsIdRequired } from '../../../services/staff-id-check.service';
import { TenantSettingsService } from '../../../services/tenant-settings.service';

interface SettingsItem {
  label: string;
  route: string;
  icon?: string;
  requiresFeature?: PlanFeature;
  addonKey?: string;
}

interface SettingsGroup {
  /** i18n-Key der Gruppen-Überschrift */
  title: string;
  items: SettingsItem[];
}

@Component({
  selector: 'app-overview',
  standalone: true,
  imports: [CommonModule, RouterLink, MatIconModule, TranslateModule],
  templateUrl: './overview.component.html',
  styleUrl: './overview.component.scss',
})
export class OverviewComponent {
  readonly plan = inject(PlanService);
  private readonly acting      = inject(ActingStaffService);
  private readonly permissions = inject(PermissionsService);
  private readonly tenantSettings = inject(TenantSettingsService);

  /** Fehlt der beim Betreten angemeldeten Person das Recht für den Bereich der Seite? (Rechte-Matrix) */
  isDenied(item: SettingsItem): boolean {
    const idRequired = settingsIdRequired(this.tenantSettings.snapshot.staffIdCheck);
    const person     = this.acting.for('settings');
    // Mitarbeiter-ID für Einstellungen abgeschaltet und niemand angemeldet: die
    // Mitarbeiter-Seite fragt beim Öffnen selbst nach (settingsPageGuard) —
    // deshalb nicht als gesperrt anzeigen.
    if (!idRequired && !person) return false;
    return !canOpenSettingsPage(item.route, person, this.permissions, idRequired);
  }

  constructor() {
    this.plan.loadAddons();
  }

  isLocked(item: SettingsItem): boolean {
    if (item.requiresFeature) return !this.plan.can(item.requiresFeature);
    if (item.addonKey)        return !this.plan.hasAddon(item.addonKey);
    return false;
  }

  isAddonItem(item: SettingsItem): boolean {
    return !!item.addonKey;
  }

  /**
   * Badge-Text für ein gesperrtes Add-on-Item — je nachdem was für dieses Add-on
   * gerade zutrifft:
   *  - "Ab Menü / Add-on"  → ab diesem Plan kostenlos enthalten, JETZT aber auch
   *                          schon separat als Add-on buchbar (z.B. Speisekarte)
   *  - "Ab Menü"           → erst ab diesem Plan überhaupt buchbar, davor keine
   *                          Möglichkeit es als Add-on zu kaufen (z.B. Packages)
   *  - "Add-on"            → jederzeit als Add-on buchbar, kein Plan-Bezug
   */
  addonBadgeLabel(item: SettingsItem): string {
    if (!item.addonKey) return '';
    const includedFrom = this.plan.addonIncludedFromLabel(item.addonKey);
    const canBuyNow     = this.plan.canPurchaseAddon(item.addonKey);

    if (!canBuyNow) {
      return `Ab ${this.plan.addonMinPlanLabel(item.addonKey)}`;
    }
    if (includedFrom) {
      return `Ab ${includedFrom} / Add-on`;
    }
    return '';
  }

  minPlanLabel(item: SettingsItem): string {
    return item.requiresFeature ? this.plan.minPlanLabel(item.requiresFeature) : '';
  }

  /**
   * Kacheln nach Aufgabe gruppiert statt alphabetisch: alphabetisch riss
   * Zusammengehöriges auseinander (z. B. standen die beiden "Online-Buchung"-
   * Seiten, Zahlungen und E-Mails weit verstreut). Innerhalb einer Gruppe
   * bewusst feste Reihenfolge nach Häufigkeit der Nutzung, nicht alphabetisch.
   *
   * Bewusst KEINE Kacheln (stehen in der linken Navigation, Routen bleiben):
   *  - Bewertungen (inkl. Ungelesen-Zähler)
   *  - Gutschein-Designer (Unterpunkt von "Gutscheine")
   *  - Reservierungsliste ("Reservierungen") und Kunden ("Kunden") —
   *    tägliche Arbeit, keine Einstellung.
   */
  readonly groups: SettingsGroup[] = [
    {
      title: 'settings.group_operations',
      items: [
        { label: 'settings.opening_hours',     route: 'oeffnungszeiten',        icon: 'schedule' },
        { label: 'settings.reservations',      route: 'reservierungen',         icon: 'event_available' },    // Buchungsregeln (Dauer, Clean-up) — nicht die Reservierungsliste
        { label: 'settings.status_labels',     route: 'status-kennzeichnungen', icon: 'flag' },               // Status, Hinweise & Gäste-Typen
        { label: 'settings.packages',          route: 'packages',               icon: 'inventory_2',    addonKey: 'packages' },
      ],
    },
    {
      title: 'settings.group_online',
      items: [
        { label: 'settings.widget_settings',   route: 'widget-einstellungen',   icon: 'widgets' },            // Online-Buchung: Einstellungen (Widget-Regeln)
        { label: 'settings.widget_designer',   route: 'widget',                 icon: 'palette' },            // Online-Buchung: Aussehen (Widget-Designer)
        { label: 'settings.payments',          route: 'kreditkarte',            icon: 'credit_card' },        // Zahlungen & Stripe
        { label: 'settings.emails',            route: 'emails',                 icon: 'mail',          requiresFeature: 'email-design' },
        { label: 'settings.menu',              route: 'speisekarte',            icon: 'menu_book',      addonKey: 'speisekarte' },
        { label: 'Virtueller Rundgang',        route: 'rundgang',               icon: '360',            addonKey: 'rundgang' },    // 360°-Rundgang fürs Widget
      ],
    },
    {
      title: 'settings.group_team',
      items: [
        { label: 'settings.staff',             route: 'mitarbeiter',            icon: 'group' },
        { label: 'settings.permissions',       route: 'rechte',                 icon: 'admin_panel_settings' },
        { label: 'settings.login',             route: 'login',                  icon: 'lock' },               // Login & Sicherheit (Sitzungsdauer, Passwort ändern)
      ],
    },
    {
      title: 'settings.group_integrations',
      items: [
        { label: 'Kalender-Sync',              route: 'kalender-sync',          icon: 'event' },              // Google/iCal
        { label: 'PMS Integration',            route: 'pms-anbindung',          icon: 'hotel',          addonKey: 'pms' },
        { label: 'Kassenschnittstelle',        route: 'kassen-anbindung',       icon: 'point_of_sale',  addonKey: 'pos' },
        { label: 'WhatsApp-Reservierung',      route: 'whatsapp-anbindung',     icon: 'chat',           addonKey: 'whatsapp' },
      ],
    },
    {
      title: 'settings.group_account',
      items: [
        { label: 'settings.abo',               route: 'abo',                    icon: 'workspace_premium' },  // Abo & Pakete
        { label: 'settings.general',           route: 'allgemein',              icon: 'tune' },               // Darstellung, gebuchte Module
        { label: 'settings.languages',         route: 'sprachen',               icon: 'translate' },
      ],
    },
  ];
}

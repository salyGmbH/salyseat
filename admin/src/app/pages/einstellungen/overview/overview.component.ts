import { Component, inject } from '@angular/core';
import { CommonModule } from '@angular/common';
import { RouterLink } from '@angular/router';
import { MatIconModule } from '@angular/material/icon';
import { TranslateModule } from '@ngx-translate/core';
import { PlanFeature, PlanService } from '../../../services/plan.service';

interface SettingsItem {
  label: string;
  route: string;
  icon?: string;
  requiresFeature?: PlanFeature;
  addonKey?: string;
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

  rows(): number {
    return Math.ceil(this.items.length / 3);
  }

  items: SettingsItem[] = [
    { label: 'settings.abo',               route: 'abo',                    icon: 'workspace_premium' },  // Abo & Pakete
    { label: 'settings.general',           route: 'allgemein',              icon: 'tune' },               // Allgemeine Einstellungen
    // Gäste-Bewertungen bewusst NICHT als Kachel: die Seite hängt bereits als
    // eigener Punkt in der linken Navigation (sidebar.component.html) — inkl.
    // Ungelesen-Zähler. Die Route /einstellungen/bewertungen bleibt bestehen.
    { label: 'settings.permissions',       route: 'rechte',                 icon: 'admin_panel_settings' },// Berechtigungen
    { label: 'settings.emails',            route: 'emails',                 icon: 'mail',          requiresFeature: 'email-design' }, // E-Mails
    // Gutschein-Designer bewusst NICHT als Kachel — gleicher Grund wie bei den
    // Bewertungen darüber: die Seite hängt als Unterpunkt von "Gutscheine" in
    // der linken Navigation (sidebar.component.html, Zeile mit
    // /einstellungen/gutschein-designer). Zwei Wege zu derselben Seite, von
    // denen einer unter "Einstellungen" einsortiert ist, obwohl die Seite dort
    // nicht mehr hingehört. Die Route bleibt bestehen.
    { label: 'Kalender-Sync',              route: 'kalender-sync',          icon: 'event' }, // Kalender-Sync (Google/iCal)
    { label: 'settings.customers',         route: 'kunden',                 icon: 'groups' },             // Kunden / Gäste
    { label: 'settings.login',             route: 'login',                  icon: 'lock' },               // Login & Sicherheit (Sitzungsdauer, Passwort ändern)
    { label: 'settings.staff',             route: 'mitarbeiter',            icon: 'group' },              // Mitarbeiterverwaltung
    { label: 'settings.opening_hours',     route: 'oeffnungszeiten',        icon: 'schedule' },           // Öffnungszeiten
    { label: 'settings.packages',          route: 'packages',               icon: 'inventory_2',    addonKey: 'packages' }, // Packages
    { label: 'PMS Integration',            route: 'pms-anbindung',          icon: 'hotel',  addonKey: 'pms' }, // PMS Integration
    { label: 'settings.reservations',      route: 'reservierungen',         icon: 'event_available' },    // Reservierungen
    { label: 'settings.reservation_list',  route: 'reservierungsliste',     icon: 'list_alt' },           // Reservierungsliste
    { label: 'settings.menu',              route: 'speisekarte',            icon: 'menu_book',      addonKey: 'speisekarte' }, // Speisekarte
    { label: 'settings.languages',         route: 'sprachen',               icon: 'translate' },          // Sprachen
    { label: 'settings.status_labels',     route: 'status-kennzeichnungen', icon: 'flag' },               // Status, Hinweise & Gäste-Typen
    { label: 'WhatsApp-Reservierung',      route: 'whatsapp-anbindung',     icon: 'chat',   addonKey: 'whatsapp' }, // WhatsApp-Reservierung
    { label: 'settings.widget_settings',   route: 'widget-einstellungen',   icon: 'widgets' },            // Widget Einstellungen
    { label: 'settings.widget_designer',   route: 'widget',                 icon: 'palette' },            // Widget-Designer
    { label: 'settings.payments',          route: 'kreditkarte',            icon: 'credit_card' },        // Zahlungen & Stripe
  ];
}

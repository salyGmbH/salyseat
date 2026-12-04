import { Routes } from '@angular/router';
import { planGuard, addonGuard } from '../../services/auth.guard';
import { settingsEntryGuard, settingsPageGuard } from '../../services/settings-access';
import { unsavedChangesGuard } from '../../shared/unsaved-changes';
import { EinstellungenComponent } from './einstellungen.component';
import { OverviewComponent } from './overview/overview.component';

import { AllgemeinComponent } from './allgemein/allgemein.component';
import { WidgetComponent } from './widget/widget.component';
import { WidgetEinstellungenComponent } from './widget-einstellungen/widget-einstellungen.component';
import { RestaurantplanComponent } from './restaurantplan/restaurantplan.component';
import { MitarbeiterComponent } from './mitarbeiter/mitarbeiter.component';

import { StatusFarbenComponent } from './status-farben/status-farben.component';

import { PackagesComponent } from './packages/packages.component';
import { ReservierungenComponent } from './reservierungen/reservierungen.component';
import { LoginComponent } from './login/login.component';
import { StatistikenComponent } from './statistiken/statistiken.component';
import { ReservierungslisteComponent } from './reservierungsliste/reservierungsliste.component';
import { SprachenComponent } from './sprachen/sprachen.component';
import { EmailsComponent } from './emails/emails.component';
import { KreditkarteComponent } from './kreditkarte/kreditkarte.component';
import { HotelAutomatischComponent } from './hotel-automatisch/hotel-automatisch.component';

// 🔥 Neu
import { RechteComponent } from './rechte/rechte.component';
import { OeffnungszeitenComponent } from './oeffnungszeiten/oeffnungszeiten.component';
import { IntegrationenComponent } from './integrationen/integrationen.component';
import { BackupComponent } from './backup/backup.component';
import { KundenComponent } from './kunden/kunden.component';
import { NotizenComponent } from './notizen/notizen.component';
import { SpeisekarteComponent } from './speisekarte/speisekarte.component';
import { RundgangComponent } from './rundgang/rundgang.component';
import { GutscheinDesignerComponent } from './gutschein-designer/gutschein-designer.component';
import { AboComponent } from './abo/abo.component';
import { PmsAnbindungComponent } from './pms-anbindung/pms-anbindung.component';
import { KassenAnbindungComponent } from './kassen-anbindung/kassen-anbindung.component';
import { WhatsappAnbindungComponent } from './whatsapp-anbindung/whatsapp-anbindung.component';
import { KalenderSyncComponent } from './kalender-sync/kalender-sync.component';
import { BewertungenComponent } from './bewertungen/bewertungen.component';

export const EINSTELLUNGEN_ROUTES: Routes = [
  // ── Eigenständige Seiten ───────────────────────────────────────────────────
  // Diese Seiten stehen direkt in der Hauptnavigation und sind für den Benutzer
  // keine Einstellung mehr. Als Kinder von EinstellungenComponent haben sie
  // deren Hülle geerbt — also die Überschrift "Einstellungen" samt Unterzeile
  // über ihrem eigenen Inhalt. Auf gleicher Ebene gerendert bringen sie ihren
  // eigenen Kopf mit, so wie Dashboard oder Statistiken auch.
  //
  // Die Pfade bleiben bewusst unter /einstellungen/: sie stehen in
  // Navigationslinks, Lesezeichen und Verlauf. Angular prüft die Routen der
  // Reihe nach, diese greifen deshalb vor dem `path: ''` mit den Kindern
  // weiter unten — die Reihenfolge hier ist also nicht kosmetisch.
  { path: 'notizen',            component: NotizenComponent,     canActivate: [planGuard('notizen')] },
  { path: 'gutschein-designer', component: GutscheinDesignerComponent, canActivate: [addonGuard('vouchers')] },
  { path: 'bewertungen',        component: BewertungenComponent, canActivate: [planGuard('bewertungen')] },
  // Reservierungsliste = tägliche Arbeit, keine Einstellung → eigener Punkt
  // "Reservierungen" in der linken Navigation (vorher nur als Kachel hier).
  { path: 'reservierungsliste', component: ReservierungslisteComponent },
  // Kunden/Gäste = tägliche Arbeit (Gast nachschlagen, Notizen, Sperre) →
  // eigener Punkt "Kunden" in der linken Navigation (vorher Kachel hier).
  // Pfad bleibt, da Dashboard, Statistiken und Raumansicht dorthin verlinken.
  { path: 'kunden',             component: KundenComponent },

  {
    path: '',
    component: EinstellungenComponent,
    // Mitarbeiter-ID einmal beim Betreten (gilt bis zum Verlassen der
    // Einstellungen); jede Seite prüft das Recht ihres Bereichs
    // (settings-access.ts — Anzeige; durchgesetzt wird im Backend).
    canActivate: [settingsEntryGuard],
    canActivateChild: [settingsPageGuard],
    children: [
      { path: '', component: OverviewComponent },

      { path: 'allgemein',      component: AllgemeinComponent },
      { path: 'widget',                component: WidgetComponent },
      { path: 'widget-einstellungen', component: WidgetEinstellungenComponent, canDeactivate: [unsavedChangesGuard] },
      { path: 'restaurantplan', component: RestaurantplanComponent },
      { path: 'mitarbeiter',    component: MitarbeiterComponent },

      // Rollen & feingranulare Berechtigungen
      { path: 'rechte',         component: RechteComponent },

      { path: 'status-kennzeichnungen', component: StatusFarbenComponent },

      { path: 'packages',          component: PackagesComponent, canActivate: [addonGuard('packages')] },
      { path: 'reservierungen',    component: ReservierungenComponent, canDeactivate: [unsavedChangesGuard] },
      { path: 'login',             component: LoginComponent },
      { path: 'statistiken',       component: StatistikenComponent },
      { path: 'sprachen',          component: SprachenComponent },
      { path: 'emails',            component: EmailsComponent,    canActivate: [planGuard('email-design')] },
      // Passwort ändern ist jetzt Teil von 'Login & Sicherheit' — alte URL umleiten.
      { path: 'sicherheit',        redirectTo: 'login', pathMatch: 'full' },
      { path: 'kreditkarte',       component: KreditkarteComponent },
      { path: 'hotel-automatisch', component: HotelAutomatischComponent },

      // Neue Bereiche
      { path: 'oeffnungszeiten', component: OeffnungszeitenComponent },
      { path: 'integrationen',   component: IntegrationenComponent },
      { path: 'backup',          component: BackupComponent },
      { path: 'speisekarte',     component: SpeisekarteComponent, canActivate: [addonGuard('speisekarte')] },
      { path: 'rundgang',        component: RundgangComponent,    canActivate: [addonGuard('rundgang')] },
      { path: 'abo',                component: AboComponent },
      { path: 'pms-anbindung',      component: PmsAnbindungComponent, canActivate: [addonGuard('pms')] },
      { path: 'kassen-anbindung',   component: KassenAnbindungComponent, canActivate: [addonGuard('pos')] },
      { path: 'whatsapp-anbindung', component: WhatsappAnbindungComponent, canActivate: [addonGuard('whatsapp')] },
      { path: 'kalender-sync',      component: KalenderSyncComponent },
      // notizen, gutschein-designer, bewertungen, reservierungsliste und kunden stehen bewusst nicht mehr
      // hier, sondern oben auf gleicher Ebene — siehe Kommentar dort.
    ]
  }
];

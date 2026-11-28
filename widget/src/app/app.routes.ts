import { Routes } from '@angular/router';
import { StartComponent } from './pages/start/start.component';
import { GutscheinComponent } from './pages/gutschein/gutschein.component';
import { BewertungComponent } from './pages/bewertung/bewertung.component';
import { StornierenComponent } from './pages/stornieren/stornieren.component';
import { AbmeldenComponent } from './pages/abmelden/abmelden.component';

export const routes: Routes = [
  { path: '', component: StartComponent, pathMatch: 'full' },
  { path: 'gutschein', component: GutscheinComponent },
  { path: 'bewertung', component: BewertungComponent },
  { path: 'stornieren', component: StornierenComponent },
  { path: 'abmelden', component: AbmeldenComponent },
  // Platzhalter für spätere Schritte des Buchungsflows:
  // { path: 'datum',     loadComponent: () => import('./pages/datum/datum.component').then(m => m.DatumComponent) },
  // { path: 'kontakt',   loadComponent: () => import('./pages/kontakt/kontakt.component').then(m => m.KontaktComponent) },
  // { path: 'bestaetigung', loadComponent: () => import('./pages/bestaetigung/bestaetigung.component').then(m => m.BestaetigungComponent) },
  { path: '**', redirectTo: '' },
];

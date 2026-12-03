import { Component, ElementRef, inject, OnDestroy, OnInit, signal, viewChild } from '@angular/core';
import { NavigationEnd, Router, RouterOutlet } from '@angular/router';
import { Subscription, filter } from 'rxjs';
import { DatePipe } from '@angular/common';
import { MatIconModule } from '@angular/material/icon';
import { SidebarComponent } from '../sidebar/sidebar.component';
import { LayoutService } from '../layout.service';
import { NotizFloatComponent } from '../../shared/notiz-float/notiz-float.component';
import { GetraenkeFloatComponent } from '../../shared/getraenke-float/getraenke-float.component';
import { StaffIdPromptComponent } from '../../shared/staff-id-prompt/staff-id-prompt.component';
import { StaffIdCheckService } from '../../services/staff-id-check.service';

@Component({
  selector: 'app-admin-layout',
  standalone: true,
  imports: [RouterOutlet, SidebarComponent, MatIconModule, DatePipe, NotizFloatComponent, GetraenkeFloatComponent, StaffIdPromptComponent],
  templateUrl: './admin-layout.component.html',
  styleUrl: './admin-layout.component.scss'
})
export class AdminLayoutComponent implements OnInit, OnDestroy {
  layout = inject(LayoutService);
  readonly staffIdCheck = inject(StaffIdCheckService);

  private readonly router = inject(Router);
  private readonly content = viewChild.required<ElementRef<HTMLElement>>('content');

  now = signal(new Date());
  private timer: ReturnType<typeof setInterval> | null = null;
  private navSub: Subscription | null = null;
  private lastPath: string | null = null;

  ngOnInit() {
    this.timer = setInterval(() => this.now.set(new Date()), 1000);

    // Gescrollt wird nicht das Fenster, sondern <main> (overflow-y: auto, siehe
    // SCSS). Angulars Scroll-Wiederherstellung kennt nur das Fenster — dadurch
    // blieb die Scroll-Position der vorigen Seite stehen und eine neu geöffnete
    // Seite (z. B. Einstellungen → Allgemein) startete mitten oder ganz unten.
    // Nur bei echtem Seitenwechsel zurücksetzen, nicht bei reinen
    // Query-Param-/Fragment-Änderungen innerhalb derselben Seite.
    this.navSub = this.router.events
      .pipe(filter((e): e is NavigationEnd => e instanceof NavigationEnd))
      .subscribe(e => {
        const path = e.urlAfterRedirects.split(/[?#]/)[0];
        if (path !== this.lastPath) this.scrollToTop();
        this.lastPath = path;
      });
  }

  /**
   * Bei NavigationEnd ist die neue Seite erst angelegt, ihr Inhalt (Karten,
   * nachgeladene Daten) rendert danach. Ein einzelnes scrollTop = 0 reichte
   * deshalb nicht in jedem Browser: Firefox' Scroll-Anchoring bzw. das
   * Nachwachsen des Inhalts verschob die Position wieder nach unten. Darum
   * zusätzlich nach dem nächsten Frame und nach dem Nachladen erneut setzen —
   * nur solange der Nutzer nicht selbst gescrollt hat.
   * Außerdem das Fenster selbst: In iPad-Safari ist 100vh höher als der
   * sichtbare Bereich (Adressleiste), dort scrollt zusätzlich das Dokument.
   */
  private scrollToTop(): void {
    const el = this.content().nativeElement;
    const reset = () => {
      el.scrollTop = 0;
      window.scrollTo(0, 0);
    };
    reset();
    let userScrolled = false;
    const onUser = () => { userScrolled = true; };
    el.addEventListener('wheel', onUser, { once: true, passive: true });
    el.addEventListener('touchmove', onUser, { once: true, passive: true });
    requestAnimationFrame(() => { if (!userScrolled) reset(); });
    setTimeout(() => { if (!userScrolled) reset(); }, 150);
    setTimeout(() => {
      if (!userScrolled) reset();
      el.removeEventListener('wheel', onUser);
      el.removeEventListener('touchmove', onUser);
    }, 600);
  }

  ngOnDestroy() {
    if (this.timer) clearInterval(this.timer);
    this.navSub?.unsubscribe();
  }
}

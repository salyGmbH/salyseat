import { Injectable } from '@angular/core';
import { WidgetDesignConfig } from './reservations.service';
import {
  darkenHex,
  ensureReadableText,
  hexToRgbString,
  mixHex,
  onPrimaryTextColor,
  surfaceTones,
} from '@shared/contrast';

/**
 * Setzt die --w-* / --preview-*-CSS-Variablen aus den Tenant-Widget-Design-
 * Einstellungen auf document.documentElement/body. Ursprünglich Teil von
 * StartComponent.applyDesign() — hierher ausgelagert, damit auch eigen-
 * ständige Gast-Seiten außerhalb des Buchungsflows (z. B. /stornieren, per
 * ?key=-Query-Param aus dem Mail-Link) dieselbe Tenant-Optik bekommen, statt
 * auf den generischen :root-Fallback-Werten zu laufen. Enthält bewusst NUR
 * die DOM/CSS-Seiteneffekte — StartComponent setzt zusätzlich eigene lokale
 * Signale (layout, headingTitle, …) für den Buchungsflow selbst, die hier
 * nicht hingehören.
 *
 * Die Farb-/Kontrast-Mathematik lag früher als private Methoden in dieser
 * Klasse und war im Admin-Designer ein zweites Mal von Hand nachgebaut.
 * Beide Kopien sind auseinandergelaufen (die Vorschau übernahm eine zu
 * kontrastarme Textfarbe, das Live-Widget ersetzte sie still). Sie liegt
 * deshalb jetzt in @shared/contrast und wird von beiden Apps importiert.
 */
@Injectable({ providedIn: 'root' })
export class WidgetDesignApplyService {

  apply(design: WidgetDesignConfig | null | undefined): void {
    if (!design) return;

    const fontMap: Record<string, string> = {
      system:  `-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif`,
      modern:  `"Trebuchet MS", "Lucida Sans Unicode", "Lucida Grande", sans-serif`,
      classic: `"Helvetica Neue", Helvetica, Arial, sans-serif`,
      serif:   `Georgia, "Times New Roman", Times, serif`,
      rounded: `"Avenir Next", "Avenir", "Nunito", sans-serif`,
      mono:    `"SF Mono", "JetBrains Mono", Menlo, Consolas, monospace`,
    };

    const sizeMap: Record<string, string> = {
      compact:  '12px',
      standard: '14px',
      large:    '16px',
    };

    const radiusMap: Record<string, number> = {
      square: 4,
      soft:   10,
      pill:   999,
    };

    const root = document.documentElement;

    const fontStack = fontMap[design.fontFamily];
    const fontSize  = sizeMap[design.fontSize];
    const radiusPx  = radiusMap[design.cornerRadius];

    // Kachel-Hintergrund (fällt auf colorBackground zurück wenn nicht gesetzt).
    // Das ist die tatsächliche, im Designer editierbare Oberfläche des
    // Widgets ("Widget-Kachel") – im Gegensatz zum älteren `colorBackground`,
    // das im Designer kein eigenes Eingabefeld mehr hat und daher als reine
    // Kontrast-Referenz veraltet/falsch sein kann.
    const cardBg = design.cardBackground ?? design.colorBackground ?? '#ffffff';

    // Frei wählbare Textfarbe gegen die tatsächliche Kachel-Oberfläche
    // absichern, damit Text/Icons/Rahmen nicht unsichtbar werden, wenn
    // Textfarbe und Kachel-Hintergrund zu ähnlich sind.
    const safeCardText = ensureReadableText(cardBg, design.colorText ?? '#1f2937');

    // Legacy --w-* variables (keep for backward compat)
    if (design.colorPrimary) {
      root.style.setProperty('--w-color-primary', design.colorPrimary);
      const rgb = hexToRgbString(design.colorPrimary);
      if (rgb) root.style.setProperty('--w-color-primary-rgb', rgb);
      root.style.setProperty('--w-color-primary-dark', darkenHex(design.colorPrimary, 20));
    }
    root.style.setProperty('--w-color-text', safeCardText);
    root.style.setProperty('--w-color-bg', cardBg);
    root.style.setProperty('--w-color-surface', cardBg);
    if (fontStack) root.style.setProperty('--w-font', fontStack);
    if (fontSize)  root.style.setProperty('font-size', fontSize);
    if (radiusPx !== undefined) {
      root.style.setProperty('--w-radius',    `${radiusPx}px`);
      root.style.setProperty('--w-radius-sm', `${Math.max(4, Math.round(radiusPx * 0.7))}px`);
    }

    // --preview-* variables for the layout components.
    // --preview-bg wurde früher direkt aus dem veralteten `colorBackground`-
    // Feld gesetzt (kein eigenes Eingabefeld im Designer mehr, blieb also oft
    // auf Weiß eingefroren). Dutzende Komponenten (Buttons, Karten, Dialoge)
    // verwenden --preview-bg aber als "die" Oberfläche des Widgets. Deshalb
    // hier konsequent an cardBg koppeln, damit Hintergrund und die dagegen
    // berechneten Text-/Rahmenfarben immer zusammenpassen.
    if (design.colorPrimary) root.style.setProperty('--preview-primary', design.colorPrimary);
    root.style.setProperty('--preview-text', safeCardText);
    root.style.setProperty('--preview-bg', cardBg);
    root.style.setProperty('--preview-card-bg', cardBg);

    // Schriftfarbe AUF der Primärfarbe (gefüllte CTA-Buttons) — Schwarz oder
    // Weiß nach tatsächlichem Kontrast, siehe onPrimaryTextColor().
    const primary = design.colorPrimary ?? '#1a2840';
    root.style.setProperty('--preview-on-primary', onPrimaryTextColor(primary));

    // Seiten-Hintergrund auf body anwenden. Jedes Layout hat ein eigenes
    // Hintergrundbild-Feld, das pageBackground überschreibt wenn gesetzt —
    // eigenständige Gast-Seiten ohne "layout"-Konzept (Storno, Bewertung)
    // haben nie ein layoutBgImage, fallen also automatisch auf pageBackground
    // zurück.
    const body = document.body;
    const html = document.documentElement;
    const layoutBgImage =
      design.layout === 'card'    ? (design.cardBackgroundImage    ?? null) :
      design.layout === 'sidebar' ? (design.sidebarBackgroundImage ?? null) :
      design.layout === 'stacked' ? (design.stackedBackgroundImage ?? null) :
      design.layout === 'planner' ? (design.plannerBackgroundImage ?? null) :
      null;
    const pb = design.pageBackground;
    // Bild-Hintergrund NICHT per `background-attachment: fixed` auf body/html:
    // iOS Safari (und einige Android-Browser) ignorieren `fixed` bzw. skalieren
    // `cover` gegen die gesamte Dokumenthöhe — das Bild erscheint dann riesig
    // und stark angeschnitten. Stattdessen liegt es als `position: fixed`-Ebene
    // (html.has-page-bg-image::before, siehe styles.scss) hinter dem Inhalt.
    const pageBgImage = layoutBgImage || (pb?.type === 'image' && pb.value ? pb.value : null);
    if (pageBgImage) {
      const cssUrl = pageBgImage.replace(/["\\]/g, '\\$&');
      html.style.setProperty('--widget-page-bg-image', `url("${cssUrl}")`);
      html.classList.add('has-page-bg-image');
      body.style.background = 'transparent';
      html.style.background = '';
    } else {
      html.style.removeProperty('--widget-page-bg-image');
      html.classList.remove('has-page-bg-image');
    }
    if (!pageBgImage && pb) {
      if (pb.type === 'color' && pb.gradient && pb.gradientColor2) {
        const grad = `linear-gradient(135deg, ${pb.value}, ${pb.gradientColor2})`;
        body.style.background = grad;
        html.style.background = grad;
      } else if (pb.type === 'color' && pb.value) {
        body.style.background = pb.value;
        html.style.background = pb.value;
      }
    }

    // Eigener Kontrast-Check für die No-Show-Notice: sie hängt (anders als
    // Buttons/Karten) außerhalb der Widget-Kachel direkt im widget-root und
    // liegt damit visuell auf dem SEITEN-Hintergrund (body/html), nicht auf
    // cardBg. --preview-text ist aber nur gegen cardBg kontrastsicher — bei
    // dunkler Kachel + hellem Seitenhintergrund (oder umgekehrt) kann die
    // Textfarbe dadurch exakt mit dem Seitenhintergrund verschmelzen und
    // unsichtbar werden. Referenzfarbe für den Seitenhintergrund ermitteln
    // (Verlauf → Mittelwert der beiden Stops; Bild → Pixelfarbe unbekannt,
    // konservativer Neutral-Fallback) und Textfarbe separat dagegen absichern.
    let pageBgRef = '#f4f5f7';
    if (!layoutBgImage && pb) {
      if (pb.type === 'color' && pb.value) {
        pageBgRef = pb.gradient && pb.gradientColor2
          ? mixHex(pb.value, pb.gradientColor2, 0.5)
          : pb.value;
      }
    }
    const noticePrimary = design.colorPrimary ?? '#2563eb';
    // Simuliert die im SCSS gesetzte rgba(primary, 0.08)-Fläche der Notice
    // opak, damit sich daraus eine feste Referenzfarbe für den Kontrast-Check
    // berechnen lässt.
    const noticeSurface = mixHex(noticePrimary, pageBgRef, 0.08);
    const safeNoticeText = ensureReadableText(noticeSurface, design.colorText ?? '#1f2937');
    root.style.setProperty('--preview-notice-text', safeNoticeText);

    // isDark bewusst gegen cardBg (die tatsächliche Oberfläche, auf der Text,
    // Rahmen und Buttons liegen) bestimmen, nicht gegen das veraltete
    // `colorBackground` – sonst werden --preview-muted/-border/-soft falsch
    // berechnet, sobald die Kachel dunkel, das alte Feld aber (mangels
    // eigenem Eingabefeld im Designer) noch hell eingefroren ist.
    const tones = surfaceTones(cardBg);
    root.style.setProperty('--preview-muted',  tones.muted);
    root.style.setProperty('--preview-border', tones.border);
    root.style.setProperty('--preview-soft',   tones.soft);

    if (fontStack) root.style.setProperty('--preview-font', fontStack);
    if (fontSize)  root.style.setProperty('--preview-base', fontSize);
    const capped = Math.min(radiusPx ?? 10, 14);
    root.style.setProperty('--preview-radius',     `${capped}px`);
    root.style.setProperty('--preview-radius-cta', `${radiusPx ?? 10}px`);
  }
}

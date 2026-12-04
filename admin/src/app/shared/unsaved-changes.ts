import { computed, signal } from '@angular/core';
import { CanDeactivateFn } from '@angular/router';

/**
 * Seiten mit eigenen Speichern-Buttons (Einstellungen) implementieren dieses
 * Interface, damit der unsavedChangesGuard beim Verlassen nachfragen kann.
 */
export interface HasUnsavedChanges {
  hasUnsavedChanges(): boolean;
}

export const UNSAVED_CHANGES_CONFIRM =
  'Es gibt ungespeicherte Änderungen. Seite trotzdem verlassen? Die Änderungen gehen verloren.';

/**
 * Fragt beim Wegnavigieren innerhalb der App nach, wenn noch etwas ungespeichert
 * ist. Schließen/Neuladen des Tabs deckt der Guard NICHT ab — dafür braucht die
 * Komponente zusätzlich einen window:beforeunload-Listener (siehe rundgang).
 */
export const unsavedChangesGuard: CanDeactivateFn<HasUnsavedChanges> = component =>
  !component?.hasUnsavedChanges?.() || confirm(UNSAVED_CHANGES_CONFIRM);

/**
 * Merkt sich pro Abschnitt den zuletzt gespeicherten (bzw. geladenen) Stand und
 * vergleicht ihn mit dem aktuellen Formularwert.
 *
 * Bewusst Snapshot-Vergleich statt "dirty = true bei jeder Eingabe": Wer einen
 * Wert ändert und wieder zurückstellt, hat nichts Ungespeichertes — sonst käme
 * die Rückfrage beim Verlassen auch dann, wenn sich nichts geändert hat, und
 * würde schnell weggeklickt werden.
 *
 * Abschnitte ohne Baseline (Daten noch nicht geladen) gelten als sauber, damit
 * die Default-Werte vor dem ersten Laden nicht als "Änderung" zählen.
 *
 * refresh() wird nicht automatisch aufgerufen: Die Formulare halten ihre Werte
 * teils in Signals, teils in plain Properties (ngModel). Die Komponenten rufen
 * refresh() daher nach Benutzer-Eingaben auf (HostListener auf input/change/click).
 */
export class DirtyTracker<K extends string> {
  private readonly baseline = new Map<K, string>();
  private readonly dirtyKeys = signal<ReadonlySet<K>>(new Set());

  readonly anyDirty = computed(() => this.dirtyKeys().size > 0);

  constructor(private readonly sections: Record<K, () => unknown>) {}

  isDirty(key: K): boolean {
    return this.dirtyKeys().has(key);
  }

  /** Aktuellen Stand als gespeichert übernehmen — ohne Argument: alle Abschnitte. */
  markClean(...keys: K[]): void {
    const targets = keys.length ? keys : (Object.keys(this.sections) as K[]);
    for (const key of targets) this.baseline.set(key, this.serialize(key));
    this.refresh();
  }

  refresh(): void {
    const dirty = new Set<K>();
    for (const [key, saved] of this.baseline) {
      if (this.serialize(key) !== saved) dirty.add(key);
    }
    const prev = this.dirtyKeys();
    if (dirty.size !== prev.size || [...dirty].some(k => !prev.has(k))) {
      this.dirtyKeys.set(dirty);
    }
  }

  private serialize(key: K): string {
    return JSON.stringify(this.sections[key]());
  }
}

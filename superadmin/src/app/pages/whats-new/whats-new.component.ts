import { Component, OnInit, inject, signal } from '@angular/core';
import { DatePipe } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { MatIconModule } from '@angular/material/icon';
import { Announcement, AnnouncementCategory, AnnouncementsService } from '../../services/announcements.service';

interface AnnouncementForm {
  title: string;
  body: string;
  category: AnnouncementCategory;
  images: string[];
  published: boolean;
}

export const CATEGORY_META: Record<AnnouncementCategory, { label: string; icon: string }> = {
  feature:     { label: 'Neue Funktion', icon: 'auto_awesome' },
  improvement: { label: 'Verbesserung',  icon: 'trending_up' },
  info:        { label: 'Hinweis',       icon: 'info' },
};

/**
 * "What's new" verwalten. Veröffentlichte Einträge erscheinen im Dashboard aller
 * aktiven Kunden, bis der jeweilige User sie als gelesen markiert.
 */
@Component({
  selector: 'app-whats-new',
  standalone: true,
  imports: [FormsModule, MatIconModule, DatePipe],
  templateUrl: './whats-new.component.html',
  // Tabelle/Fenster bewusst mit den Styles der Add-on-Verwaltung — gleiche Optik im Superadmin.
  styleUrls: ['../addons/addons.component.scss', './whats-new.component.scss'],
})
export class WhatsNewComponent implements OnInit {
  private readonly svc = inject(AnnouncementsService);

  readonly items   = signal<Announcement[]>([]);
  readonly loading = signal(true);

  readonly modalOpen = signal(false);
  readonly editingId = signal<string | null>(null);
  readonly saving    = signal(false);
  readonly error     = signal('');
  form: AnnouncementForm = this.emptyForm();

  readonly categories = (Object.keys(CATEGORY_META) as AnnouncementCategory[]).map(key => ({ key, ...CATEGORY_META[key] }));
  readonly maxTitle  = 140;
  readonly maxBody   = 4000;
  readonly maxImages = 4;

  /** Anzahl laufender Bild-Uploads. */
  readonly uploading = signal(0);
  readonly dragOver  = signal(false);

  ngOnInit(): void {
    this.load();
  }

  load(): void {
    this.loading.set(true);
    this.svc.list().subscribe({
      next: list => { this.items.set(list); this.loading.set(false); },
      error: () => this.loading.set(false),
    });
  }

  meta(c: AnnouncementCategory) { return CATEGORY_META[c]; }

  publishedCount(): number { return this.items().filter(i => i.published).length; }

  openCreate(): void {
    this.form = this.emptyForm();
    this.editingId.set(null);
    this.error.set('');
    this.modalOpen.set(true);
  }

  openEdit(a: Announcement): void {
    this.form = { title: a.title, body: a.body, category: a.category, images: [...(a.images ?? [])], published: a.published };
    this.editingId.set(a.id);
    this.error.set('');
    this.modalOpen.set(true);
  }

  closeModal(): void { this.modalOpen.set(false); }

  save(): void {
    if (this.uploading() > 0) {
      this.error.set('Bitte warten, bis alle Bilder hochgeladen sind.');
      return;
    }
    if (!this.form.title.trim() || !this.form.body.trim()) {
      this.error.set('Titel und Text sind Pflichtfelder.');
      return;
    }
    this.saving.set(true);
    this.error.set('');
    const dto = { ...this.form, title: this.form.title.trim(), body: this.form.body.trim() };
    const id = this.editingId();
    (id ? this.svc.update(id, dto) : this.svc.create(dto)).subscribe({
      next: () => { this.saving.set(false); this.modalOpen.set(false); this.load(); },
      error: err => { this.saving.set(false); this.error.set(err.error?.error ?? 'Fehler beim Speichern.'); },
    });
  }

  /** Schnell veröffentlichen / zurückziehen direkt aus der Liste. */
  togglePublished(a: Announcement, event: Event): void {
    event.stopPropagation();
    const publish = !a.published;
    if (publish && !confirm(`„${a.title}" veröffentlichen? Der Eintrag erscheint sofort im Dashboard aller aktiven Kunden.`)) return;
    this.svc.update(a.id, { published: publish }).subscribe(() => this.load());
  }

  remove(a: Announcement, event: Event): void {
    event.stopPropagation();
    if (!confirm(`„${a.title}" endgültig löschen?${a.published ? ' Er verschwindet sofort aus allen Kunden-Dashboards.' : ''}`)) return;
    this.svc.delete(a.id).subscribe(() => this.load());
  }

  // ── Bilder ──────────────────────────────────────────────────────────────
  onImagesSelected(event: Event): void {
    const input = event.target as HTMLInputElement;
    this.uploadFiles(Array.from(input.files ?? []));
    input.value = '';
  }

  onDragOver(e: DragEvent): void { e.preventDefault(); this.dragOver.set(true); }
  onDragLeave(): void { this.dragOver.set(false); }
  onDrop(e: DragEvent): void {
    e.preventDefault();
    this.dragOver.set(false);
    this.uploadFiles(Array.from(e.dataTransfer?.files ?? []));
  }

  /** Nacheinander hochladen, nur so viele wie noch Platz ist. */
  private uploadFiles(files: File[]): void {
    const free = this.maxImages - this.form.images.length - this.uploading();
    const images = files.filter(f => /^image\/(jpeg|png|webp|gif)$/.test(f.type));
    if (images.length < files.length) this.error.set('Nur JPEG, PNG, WebP und GIF sind erlaubt.');
    if (images.length > free) this.error.set(`Maximal ${this.maxImages} Bilder pro Neuigkeit.`);

    for (const file of images.slice(0, Math.max(0, free))) {
      if (file.size > 5 * 1024 * 1024) {
        this.error.set(`„${file.name}" ist größer als 5 MB.`);
        continue;
      }
      this.uploading.update(n => n + 1);
      this.svc.uploadImage(file).subscribe({
        next: res => {
          this.form.images = [...this.form.images, res.url];
          this.uploading.update(n => n - 1);
        },
        error: err => {
          this.uploading.update(n => n - 1);
          this.error.set(err.error?.error ?? `„${file.name}" konnte nicht hochgeladen werden.`);
        },
      });
    }
  }

  /** Platzhalter für laufende Uploads (Lade-Kacheln). */
  uploadSlots(): number[] {
    return Array.from({ length: this.uploading() }, (_, i) => i);
  }

  removeImage(i: number): void {
    this.form.images = this.form.images.filter((_, idx) => idx !== i);
  }

  /** Reihenfolge ändern — das erste Bild ist im Dashboard das große. */
  moveImage(i: number, dir: -1 | 1): void {
    const j = i + dir;
    if (j < 0 || j >= this.form.images.length) return;
    const next = [...this.form.images];
    [next[i], next[j]] = [next[j], next[i]];
    this.form.images = next;
  }

  private emptyForm(): AnnouncementForm {
    return { title: '', body: '', category: 'feature', images: [], published: false };
  }
}

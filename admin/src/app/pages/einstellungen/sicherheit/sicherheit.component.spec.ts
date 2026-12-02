import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { provideRouter } from '@angular/router';
import { TranslateModule } from '@ngx-translate/core';

import { SicherheitComponent } from './sicherheit.component';

describe('SicherheitComponent', () => {
  let component: SicherheitComponent;
  let fixture: ComponentFixture<SicherheitComponent>;

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [SicherheitComponent, TranslateModule.forRoot()],
      providers: [provideHttpClient(), provideRouter([])],
    })
    .compileComponents();

    fixture = TestBed.createComponent(SicherheitComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  });

  it('should create', () => {
    expect(component).toBeTruthy();
  });
});

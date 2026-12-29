import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';

import { Reports } from './reports';

describe('Reports', () => {
  let component: Reports;
  let fixture: ComponentFixture<Reports>;
  let http: HttpTestingController;

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [Reports],
      providers: [provideHttpClient(), provideHttpClientTesting()],
    }).compileComponents();

    fixture = TestBed.createComponent(Reports);
    component = fixture.componentInstance;
    http = TestBed.inject(HttpTestingController);
    fixture.detectChanges();
  });

  it('loads the client report history', () => {
    http.expectOne('/api/reports?page=1').flush({
      reports: [{ id: 1, name: 'Compliance Status Report', type: 'Compliance Status Report', file_path: '/uploads/reports/x.pdf', format: 'pdf', created_at: '2026-12-01 10:00:00' }],
      total: 1, page: 1, last_page: 1,
    });
    expect(component.reports.length).toBe(1);
    expect(component.total).toBe(1);
  });

  it('rejects an inverted date range without calling the API', () => {
    http.expectOne('/api/reports?page=1').flush({ reports: [], total: 0, page: 1, last_page: 1 });
    component.selectType('my_orders');
    component.startDate = '2026-12-31';
    component.endDate = '2026-01-01';
    component.generate();
    expect(component.isError).toBe(true);
    http.verify();
  });
});

import { Component, OnInit, computed, inject, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { HttpClient, HttpHeaders } from '@angular/common/http';

interface StudyGroup {
  id: number;
  name: string;
  group_type: string;
}

interface Subject {
  id: number;
  name: string;
  short_name: string;
}

interface User {
  id: number;
  email: string;
  first_name: string;
  last_name: string;
  role: 'STUDENT' | 'STAROSTA';
  groups: StudyGroup[];
}

interface Task {
  id: number;
  title: string;
  description: string | null;
  deadline: string;
  location: string | null;
  scope: 'GLOBAL' | 'GROUP' | 'PRIVATE';
  status: 'TODO' | 'IN_PROGRESS' | 'DONE';
  subject_id: number | null;
  group_id: number | null;
  author_id: number;
  subject_name: string | null;
  subject_short: string | null;
  group_name: string | null;
  author_name: string;
}

interface CalendarDay {
  key: string;
  dayNumber: number | null;
  dateStr: string | null;
  isToday: boolean;
  tasks: Task[];
}

@Component({
  selector: 'app-root',
  standalone: true,
  imports: [CommonModule, FormsModule],
  templateUrl: './app.component.html',
  styleUrls: ['./app.component.css']
})
export class AppComponent implements OnInit {
  private http = inject(HttpClient);
  private readonly apiUrl = 'http://localhost:8000/api';

  // Stan aplikacji (Angular Signals)
  token = signal<string | null>(null);
  user = signal<User | null>(null);
  tasks = signal<Task[]>([]);
  groups = signal<StudyGroup[]>([]);
  subjects = signal<Subject[]>([]);

  authMode = signal<'login' | 'register'>('login');
  viewMode = signal<'list' | 'calendar'>('list');
  scopeFilter = signal<'ALL' | 'GLOBAL' | 'GROUP' | 'PRIVATE'>('ALL');
  errorMsg = signal<string>('');
  successMsg = signal<string>('');
  loading = signal<boolean>(false);

  // Stan kalendarza
  currentYear = signal<number>(new Date().getFullYear());
  currentMonth = signal<number>(new Date().getMonth());

  // Formularz logowania i rejestracji
  loginEmail = 'adam@studyflow.pl';
  loginPassword = '';

  regFirstName = '';
  regLastName = '';
  regEmail = '';
  regPassword = '';
  regRole: 'STUDENT' | 'STAROSTA' = 'STUDENT';
  regGroupId = '1';

  // Formularz nowego zadania
  newTitle = '';
  newDescription = '';
  newDeadline = '2026-12-22T12:00';
  newLocation = '';
  newScope: 'GLOBAL' | 'GROUP' | 'PRIVATE' = 'PRIVATE';
  newSubjectId = '1';
  newGroupId = '1';

  readonly weekDays = ['Pn', 'Wt', 'Śr', 'Cz', 'Pt', 'So', 'Nd'];
  readonly monthNames = [
    'Styczeń', 'Luty', 'Marzec', 'Kwiecień', 'Maj', 'Czerwiec',
    'Lipiec', 'Sierpień', 'Wrzesień', 'Październik', 'Listopad', 'Grudzień'
  ];

  // Zadania przefiltrowane wg zasięgu
  filteredTasks = computed(() => {
    const scope = this.scopeFilter();
    const list = this.tasks();
    if (scope === 'ALL') return list;
    return list.filter(t => t.scope === scope);
  });

  // Liczniki na pasku filtrów
  counts = computed(() => {
    const list = this.tasks();
    return {
      all: list.length,
      global: list.filter(t => t.scope === 'GLOBAL').length,
      group: list.filter(t => t.scope === 'GROUP').length,
      private: list.filter(t => t.scope === 'PRIVATE').length
    };
  });

  // Siatka kalendarza miesięcznego
  calendarDays = computed<CalendarDay[]>(() => {
    const year = this.currentYear();
    const month = this.currentMonth();
    const tasksList = this.filteredTasks();

    const firstDay = new Date(year, month, 1).getDay();
    const startOffset = (firstDay + 6) % 7; // Poniedziałek jako 1. dzień tygodnia
    const daysInMonth = new Date(year, month + 1, 0).getDate();

    const today = new Date();
    const todayStr = `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, '0')}-${String(today.getDate()).padStart(2, '0')}`;

    const cells: CalendarDay[] = [];
    for (let i = 0; i < startOffset; i++) {
      cells.push({ key: `empty-${i}`, dayNumber: null, dateStr: null, isToday: false, tasks: [] });
    }

    for (let d = 1; d <= daysInMonth; d++) {
      const dateStr = `${year}-${String(month + 1).padStart(2, '0')}-${String(d).padStart(2, '0')}`;
      const dayTasks = tasksList.filter(t => t.deadline.startsWith(dateStr));
      cells.push({
        key: dateStr,
        dayNumber: d,
        dateStr,
        isToday: dateStr === todayStr,
        tasks: dayTasks
      });
    }

    return cells;
  });

  ngOnInit(): void {
    this.loadMeta();
    const savedToken = localStorage.getItem('sf_token');
    const savedUser = localStorage.getItem('sf_user');
    if (savedToken && savedUser) {
      this.token.set(savedToken);
      this.user.set(JSON.parse(savedUser));
      this.loadTasks();
    }
  }

  private authHeaders(): HttpHeaders {
    return new HttpHeaders({
      Authorization: `Bearer ${this.token() || ''}`
    });
  }

  loadMeta(): void {
    this.http.get<{ groups: StudyGroup[]; subjects: Subject[] }>(`${this.apiUrl}/meta`).subscribe({
      next: res => {
        this.groups.set(res.groups);
        this.subjects.set(res.subjects);
        if (res.groups.length > 0) {
          this.regGroupId = String(res.groups[0].id);
          this.newGroupId = String(res.groups[0].id);
        }
        if (res.subjects.length > 0) {
          this.newSubjectId = String(res.subjects[0].id);
        }
      },
      error: () => {
        this.errorMsg.set('Brak połączenia z backendem PHP (sprawdź czy działa localhost:8000).');
      }
    });
  }

  login(): void {
    this.errorMsg.set('');
    this.successMsg.set('');
    this.loading.set(true);

    this.http.post<{ token: string; user: User }>(`${this.apiUrl}/login`, {
      email: this.loginEmail,
      password: this.loginPassword
    }).subscribe({
      next: res => {
        this.loading.set(false);
        this.saveSession(res.token, res.user);
        this.loadTasks();
      },
      error: (err: any) => {
        this.loading.set(false);
        this.errorMsg.set(err?.error?.error || 'Błąd logowania.');
      }
    });
  }

  register(): void {
    this.errorMsg.set('');
    this.successMsg.set('');
    this.loading.set(true);

    this.http.post<{ token: string; user: User }>(`${this.apiUrl}/register`, {
      email: this.regEmail,
      password: this.regPassword,
      first_name: this.regFirstName,
      last_name: this.regLastName,
      role: this.regRole,
      group_id: Number(this.regGroupId)
    }).subscribe({
      next: res => {
        this.loading.set(false);
        this.saveSession(res.token, res.user);
        this.loadTasks();
      },
      error: (err: any) => {
        this.loading.set(false);
        this.errorMsg.set(err?.error?.error || 'Błąd rejestracji.');
      }
    });
  }

  private saveSession(token: string, user: User): void {
    this.token.set(token);
    this.user.set(user);
    localStorage.setItem('sf_token', token);
    localStorage.setItem('sf_user', JSON.stringify(user));
    if (user.groups && user.groups.length > 0) {
      this.newGroupId = String(user.groups[0].id);
    }
  }

  logout(): void {
    this.token.set(null);
    this.user.set(null);
    this.tasks.set([]);
    this.errorMsg.set('');
    this.successMsg.set('');
    localStorage.removeItem('sf_token');
    localStorage.removeItem('sf_user');
  }

  loadTasks(): void {
    this.http.get<Task[]>(`${this.apiUrl}/tasks`, { headers: this.authHeaders() }).subscribe({
      next: res => this.tasks.set(res),
      error: (err: any) => {
        if (err?.status === 401) {
          this.logout();
        }
        this.errorMsg.set(err?.error?.error || 'Nie udało się pobrać zadań.');
      }
    });
  }

  addTask(): void {
    this.errorMsg.set('');
    this.successMsg.set('');

    const payload = {
      title: this.newTitle,
      description: this.newDescription,
      deadline: this.newDeadline,
      location: this.newLocation,
      scope: this.newScope,
      subject_id: this.newSubjectId ? Number(this.newSubjectId) : null,
      group_id: this.newScope === 'GROUP' ? Number(this.newGroupId) : null
    };

    this.http.post(`${this.apiUrl}/tasks`, payload, { headers: this.authHeaders() }).subscribe({
      next: () => {
        this.newTitle = '';
        this.newDescription = '';
        this.newLocation = '';
        this.successMsg.set('Dodano nowe zadanie do harmonogramu.');
        this.loadTasks();
      },
      error: (err: any) => {
        this.errorMsg.set(err?.error?.error || 'Nie udało się dodać zadania.');
      }
    });
  }

  cycleStatus(task: Task): void {
    const order: Array<'TODO' | 'IN_PROGRESS' | 'DONE'> = ['TODO', 'IN_PROGRESS', 'DONE'];
    const nextStatus = order[(order.indexOf(task.status) + 1) % order.length];

    this.http.patch(
      `${this.apiUrl}/tasks/${task.id}`,
      { status: nextStatus },
      { headers: this.authHeaders() }
    ).subscribe({
      next: () => this.loadTasks(),
      error: (err: any) => this.errorMsg.set(err?.error?.error || 'Błąd zmiany statusu.')
    });
  }

  deleteTask(task: Task): void {
    this.http.delete(`${this.apiUrl}/tasks/${task.id}`, { headers: this.authHeaders() }).subscribe({
      next: () => this.loadTasks(),
      error: (err: any) => this.errorMsg.set(err?.error?.error || 'Brak uprawnień do usunięcia.')
    });
  }

  prevMonth(): void {
    if (this.currentMonth() === 0) {
      this.currentMonth.set(11);
      this.currentYear.update(y => y - 1);
    } else {
      this.currentMonth.update(m => m - 1);
    }
  }

  nextMonth(): void {
    if (this.currentMonth() === 11) {
      this.currentMonth.set(0);
      this.currentYear.update(y => y + 1);
    } else {
      this.currentMonth.update(m => m + 1);
    }
  }

  scopeLabel(scope: string): string {
    if (scope === 'GLOBAL') return 'Globalny (Rocznik)';
    if (scope === 'GROUP') return 'Grupowy';
    return 'Prywatny';
  }

  statusLabel(status: string): string {
    if (status === 'IN_PROGRESS') return 'W trakcie';
    if (status === 'DONE') return 'Zrobione';
    return 'Do zrobienia';
  }
}

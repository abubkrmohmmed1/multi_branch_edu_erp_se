# نظام إدارة المؤسسات التعليمية متعددة الأفرع (Multi-Branch Educational ERP System)

[![Laravel 12](https://img.shields.io/badge/Backend-Laravel%2012-red)](#)
[![Flutter](https://img.shields.io/badge/Frontend-Flutter%20(Staff%20%26%20Portal)-blue)](#)
[![Accounting](https://img.shields.io/badge/Accounting-Odoo%2017%20Inspired-emerald)](#)
[![AI](https://img.shields.io/badge/AI-Multi--Provider%20%2B%20Visuals-amber)](#)
[![Docs-as-Code](https://img.shields.io/badge/Docs--as--Code-Markdown%20%2B%20Mermaid-purple)](#)

## نظرة عامة على النظام (System Overview)

نظام **إدارة المؤسسات التعليمية متعددة الأفرع (Multi-Branch Educational ERP System)** هو منصة تعليمية وإدارية ومالية متكاملة تضم خادم **Laravel 12** (REST API + لوحة تحكم ويب `/admin` + لوحة المزوّد `/provider/console`)، وتطبيقي **Flutter**: تطبيق الإدارة والموظفين (`frontend/`) وبوابة الأسرة والطالب (`frontend_portal/`), مع عزل صارم للأفرع (`Branch Isolation`) ودعم تعدد العملات (`SDG`, `EGP`, `SAR`).

```mermaid
flowchart TB
    subgraph Clients["تطبيقات وواجهات النظام"]
        StaffApp["تطبيق الإدارة والموظفين<br/>(Flutter: frontend/)"]
        PortalApp["بوابة ولي الأمر والطالب<br/>(Flutter: frontend_portal/)"]
        WebAdmin["لوحة الإدارة المركزية<br/>(Laravel Blade: /admin)"]
        ProviderWeb["لوحة تجهيز المزوّد<br/>(Laravel Blade: /provider/console)"]
    end

    subgraph Core["الخادم المركزي (Laravel 12 API — backend/)"]
        AuthRBAC["Auth + RBAC + BranchIsolation + AuditMutationMiddleware"]
        OdooLedger["المحاسبة المزدوجة (Odoo 17)<br/>Journals • Moves • Credit Notes • Bankak"]
        AcademicHR["الشؤون الأكاديمية والقبول<br/>HR والباركود • المخازن • الواجبات"]
        AiRouter["موزّع الذكاء الاصطناعي<br/>Gemini • Gemma 3 • Groq • OpenRouter • Cloudflare Flux"]
    end

    DB[("SQLite / MySQL / PostgreSQL<br/>+ Local Storage (PDFs, Receipts, Visuals)")]

    StaffApp & PortalApp --> AuthRBAC
    WebAdmin & ProviderWeb --> Core
    AuthRBAC --> OdooLedger & AcademicHR & AiRouter
    OdooLedger & AcademicHR & AiRouter --> DB
```

---

### الوحدات الرئيسية المنفّذة (Implemented Modules)

1. **الإدارة المالية والمحاسبية المستلهمة من Odoo 17 (`Odoo 17 Accounting`):**
   - دليل حسابات ويوميات (`account_accounts`, `account_journals`: `CSH`, `BNK`, `INV`, `PAY`, `GEN`).
   - قيود يومية مزدوجة متوازنة تلقائياً (`account_moves`, `account_move_lines`) عند الفوترة، السداد، اعتماد بنكك، الرواتب، وإغلاق السنة.
   - إشعارات الدائن العكسية (`POST /api/v1/invoices/{id}/credit-note`)، وميزان المراجعة (`trial_balance`)، وإعدادات مالية وخصم الإخوة التلقائي.
   - رفع صور إيصالات تحويلات **بنكك** من ولي الأمر/الموظف ومطابقتها من المحاسب (`bank_reconciliation_matches`).
2. **الإدارة الأكاديمية وشؤون الطلاب والبوابات:**
   - القبول والتسجيل، ربط الإخوة آلياً، النقل بين الأفرع، الحضور، الجداول الخالية من التعارض، الامتحانات وبنك الأسئلة.
   - رفع وتنزيل ملفات **PDF** للمقررات، إرفاق ملفات الواجبات، ورفع تسليمات حلول الطلاب (`assignment_submissions`).
3. **الذكاء الاصطناعي التفاعلي ومستشار الأداء (`Multi-Provider AI & Visual Studio`):**
   - موزع متعدد المزوّدين مع Failover تلقائي (`Gemini` → `Gemma 3 27B` → `Groq` → `OpenRouter`) وقص صفحات PDF (`PdfSliceService`).
   - توليد **مخططات تفاعلية (`visual_diagram`)** مع تصديرها كصور **PNG عالية الدقة**، و**رسوم توضيحية (`visual_illustration`)** عبر Cloudflare `flux-1-schnell`، إضافة لتلخيص الدروس وبطاقات المذاكرة وبنك الأسئلة.
   - **مستشار الأداء الذكي (`Zero-PII`):** تحليل تقارير الإدارة والمالية والـ HR والأكاديمية دون إرسال أي بيانات شخصية.
   - تحكم كامل في الحصة الشهرية (`ai_enforce_monthly_quota` وتصفير الاستهلاك) من `/provider/console`.
4. **الموارد البشرية، المخازن، والتدقيق الشامل (`HR & Audit Trail`):**
   - حضور الموظفين بالباركود، مسيرات الرواتب، المخازن والعُهد، وتوثيق شامل لكل عملية في `audit_logs` (المنفّذ، الدور، الفرع، الـ IP، والتفاصيل) مع واجهة عرض في الويب والتطبيق.

---

## هيكل المستودع (Repository Structure)

```text
multi_branch_edu_erp_se/
├── README.md                        # نظرة عامة على النظام، المعمارية، وأوامر التشغيل
├── FINAL_REPORT.md                  # التقرير الهندسي النهائي الشامل + الملحق التنفيذي
├── backend/                         # خادم Laravel 12 (API + /admin + /provider/console + 11 Test Suites)
├── frontend/                        # تطبيق الإدارة والموظفين (Flutter — Butter Cream & Forest Green)
├── frontend_portal/                 # تطبيق بوابة ولي الأمر والطالب (Flutter)
├── frontend-web/                    # نموذج واجهة ويب أولي
├── docs/
│   ├── 01-software-process.md       # نماذج دورة حياة البرمجيات ومراحل النظام
│   ├── 02-agile-planning.md         # قصص المستخدمين، Product Backlog، وخطة Sprints
│   ├── 03-uml-diagrams.md           # مخططات UML والمعمارية المحدثة بصيغة Mermaid
│   ├── 04-software-management.md    # استراتيجية GitFlow، Conventional Commits، وKanban
│   └── 05-ethics.md                 # أخلاقيات المهنة والخصوصية وفق ACM/IEEE
└── scripts/
    └── setup-github-issues.sh       # سكربت أتمتة GitHub Issues
```

---

## التشغيل السريع (Quick Start)

```powershell
# 1. الباك إند ولوحة الويب (/admin و /provider/console)
cd backend
composer install
php artisan migrate --force
php artisan db:seed --class=ComprehensiveDemoSeeder
php artisan serve --host=127.0.0.1 --port=8008

# 2. تطبيق الإدارة (Flutter)
cd ../frontend
flutter pub get
flutter run -d windows

# 3. بوابة ولي الأمر والطالب (Flutter)
cd ../frontend_portal
flutter pub get
flutter run -d windows
```

---

## روابط التوثيق (Documentation Links)

| القسم | الوصف | الرابط |
| :--- | :--- | :--- |
| **1. هندسة العمليات البرمجية** | مقارنة Waterfall وAgile، مبررات Scrum، ومراحل التطوير | [docs/01-software-process.md](./docs/01-software-process.md) |
| **2. التخطيط الرشيق (Agile)** | User Stories، Product Backlog، وخطة Sprints | [docs/02-agile-planning.md](./docs/02-agile-planning.md) |
| **3. مخططات UML والمعمارية** | Use Case, Class, Activity, Sequence, AI & Odoo 17 Diagrams | [docs/03-uml-diagrams.md](./docs/03-uml-diagrams.md) |
| **4. إدارة البرمجيات** | GitFlow، Conventional Commits، وKanban | [docs/04-software-management.md](./docs/04-software-management.md) |
| **5. أخلاقيات المهنة** | الخصوصية، Zero-PII AI، وسجل التدقيق Audit Trail | [docs/05-ethics.md](./docs/05-ethics.md) |
| **التقرير النهائي الشامل** | التقرير الهندسي الكامل + التحديث التنفيذي | [FINAL_REPORT.md](./FINAL_REPORT.md) |

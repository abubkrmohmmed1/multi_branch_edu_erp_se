# 3. مخططات النمذجة الموحدة والمعمارية المحدثة (UML & System Diagrams)

تم تصميم وتحديث جميع المخططات بلغة **Mermaid** لتعكس البنية الفعلية المنفّذة للنظام (Laravel 12 API + لوحة `/admin` + Odoo 17 Accounting + Multi-Provider AI + تطبيقي Flutter).

---

## 3.1 مخطط حالات الاستخدام (Use Case Diagram)

```mermaid
flowchart LR
    %% Actors
    Provider["مزوّد الخدمة<br/>(Provider)"]
    Admin["المدير العام / مدير الفرع<br/>(Super Admin / Director)"]
    Reg["القبول والتسجيل<br/>(Admissions)"]
    Acc["المحاسب / المدير المالي<br/>(Accountant / Finance)"]
    Teacher["المعلم والمشرف<br/>(Teacher / Supervisor)"]
    HR["الموارد البشرية<br/>(HR Officer)"]
    Guardian["ولي الأمر<br/>(Guardian Portal)"]
    Student["الطالب<br/>(Student Portal)"]

    subgraph ERP["نظام مدار الأفرع التعليمي (Multi-Branch Edu ERP)"]
        UC0(["تجهيز الباقات وحدود AI<br/>/provider/console"])
        UC1(["تسجيل طالب وربط الإخوة<br/>Admissions & Sibling Match"])
        UC2(["إدارة الفواتير والقيود المزدوجة<br/>Odoo 17 Ledger & Credit Notes"])
        UC3(["رفع إشعار بنكك + صورة الإيصال<br/>Upload Bankak Receipt"])
        UC4(["مطابقة الإيصال واعتماد الدفع<br/>Bank Reconciliation"])
        UC5(["المقررات والـ PDF والواجبات<br/>Courses, Media & Submissions"])
        UC6(["توليد المخططات والصور التفاعلية<br/>AI Visuals + PNG Export"])
        UC7(["مستشار الأداء الذكي Zero-PII<br/>AI Executive Advisor"])
        UC8(["حضور الباركود ومسيرات الرواتب<br/>Barcode HR & Payroll"])
        UC9(["سجل التدقيق الشامل<br/>Audit Trail (/admin/audit-logs)"])
    end

    Provider --> UC0
    Admin --> UC1 & UC7 & UC9
    Reg --> UC1
    Acc --> UC2 & UC4
    Guardian --> UC3
    Teacher --> UC5 & UC6
    Student --> UC5 & UC6
    HR --> UC8

    UC2 -. "<<include>>" .-> UC9
    UC4 -. "<<include>>" .-> UC2
    UC4 -. "<<include>>" .-> UC9
    UC8 -. "<<include>>" .-> UC2
```

---

## 3.2 مخطط الفئات والكيانات الأساسية (Class & Ledger Diagram)

```mermaid
classDiagram
    class Branch {
        +BigInt id
        +String code
        +String name
        +String currency_code
        +Boolean is_active
    }

    class Student {
        +BigInt id
        +BigInt branch_id
        +BigInt guardian_id
        +String academic_code
        +String full_name
        +String grade_level
        +Decimal sibling_discount_percent
        +Decimal opening_balance
    }

    class Invoice {
        +BigInt id
        +BigInt branch_id
        +BigInt student_id
        +BigInt move_id
        +String invoice_number
        +Decimal net_amount
        +Decimal paid_amount
        +String status
        +String state
    }

    class AccountJournal {
        +BigInt id
        +BigInt branch_id
        +String code
        +String type
        +String currency_code
    }

    class AccountMove {
        +BigInt id
        +BigInt branch_id
        +BigInt journal_id
        +String name
        +String move_type
        +String state
        +BigInt reversed_entry_id
    }

    class AccountMoveLine {
        +BigInt id
        +BigInt move_id
        +BigInt account_id
        +Decimal debit
        +Decimal credit
        +Decimal balance
        +Boolean reconciled
    }

    class PaymentNotice {
        +BigInt id
        +BigInt invoice_id
        +BigInt guardian_id
        +Decimal amount
        +String reference_no
        +String receipt_image_path
        +String status
    }

    class LessonVisualAsset {
        +BigInt id
        +BigInt course_id
        +BigInt lesson_id
        +String kind
        +LongText payload_json
        +String file_path
        +String status
    }

    class AuditLog {
        +BigInt id
        +BigInt branch_id
        +BigInt user_id
        +String actor_name
        +String actor_role
        +String ip_address
        +String action
        +String entity_type
    }

    Branch "1" --> "0..*" Student : scopes
    Branch "1" --> "0..*" AccountJournal : owns
    Student "1" --> "0..*" Invoice : billed
    Invoice "1" --> "0..1" AccountMove : posts
    AccountJournal "1" --> "0..*" AccountMove : records
    AccountMove "1" --> "2..*" AccountMoveLine : balanced_lines
    Invoice "1" --> "0..*" PaymentNotice : settled_via
    Branch "1" --> "0..*" AuditLog : audited_in
    Branch "1" --> "0..*" LessonVisualAsset : hosts
```

---

## 3.3 مخطط النشاط (Activity Diagram)
### دورة إشعار دفع بنكك بالصورة + الترحيل المحاسبي (Odoo 17)

```mermaid
flowchart TD
    Start(["ولي الأمر يفتح فاتورة مفتوحة في بوابة الأسرة"]) --> PickImg["إدخال رقم المرجع والمبلغ وإرفاق صورة الإيصال"]
    PickImg --> SubmitNotice["POST /api/v1/portal/payment-notices"]
    SubmitNotice --> SaveNotice["حفظ الإيصال على القرص + حالة pending + توثيق AuditLog"]
    SaveNotice --> AccountantView["المحاسب يفتح شاشة المطابقة أو /admin/finance"]
    AccountantView --> PreviewImg["معاينة صورة الإيصال ومطابقة المبلغ والمرجع"]
    PreviewImg --> Decision{"هل التحويل<br/>صحيح ومطابق؟"}
    Decision -- "لا (رفض)" --> Reject["تحديث حالة الإشعار إلى rejected + تسجيل السبب"]
    Decision -- "نعم (اعتماد)" --> LockTx["بدء DB::transaction مع lockForUpdate()"]
    LockTx --> CreatePay["إنشاء سند Payment + تحديث paid_amount وحالة الفاتورة"]
    CreatePay --> PostMove["ترحيل قيد مزدوج BNK: من ح/ بنكك إلى ح/ الذمم المدينة"]
    PostMove --> MatchBank["تحديث bank_reconciliation_matches و reconciled = true"]
    MatchBank --> EndDone(["اكتمال السداد وتحديث ميزان المراجعة"])
```

---

## 3.4 مخطط التتابع (Sequence Diagram)
### توليد المحتوى التفاعلي والصور عبر الموزّع متعدد المزوّدين + التصدير إلى PNG

```mermaid
sequenceDiagram
    autonumber
    actor Teacher as المعلم (Flutter / Web)
    participant API as AiAssistantController
    participant Job as ProcessAiGenerationJob
    participant Slicer as PdfSliceService (pypdf)
    participant Router as MultiProviderRouter
    participant CF as Cloudflare flux-1-schnell
    participant StudentUI as بوابة الطالب (Flutter)

    Teacher->>API: POST /api/v1/ai/generate (action_type, page_from..page_to)
    API->>API: فحص الكاش + حجز الحصة ذرياً (staff pool)
    API->>Job: إرسال المهمة للطابور
    Job->>Slicer: قص الصفحات المطلوبة فقط من PDF (إن وجدت)
    Slicer-->>Job: PDF مصغّر أو نص مختصر
    Job->>Router: طلب التوليد المهيكل (Gemini -> Gemma 3 -> Groq -> OpenRouter)
    alt action_type == visual_illustration
        Router-->>Job: وصف المشهد بالإنجليزية + تسميات عربية
        Job->>CF: توليد الصورة الإيضاحية (flux-1-schnell)
        CF-->>Job: صورة PNG محفوظة في lesson_visual_assets
    else action_type == visual_diagram
        Router-->>Job: JSON تفاعلي (nodes, edges, scene_type)
    end
    Teacher->>API: POST /api/v1/ai/generations/{id}/approve
    API->>API: اعتماد المخرج في lesson_visual_assets
    StudentUI->>API: عرض المخطط التفاعلي أو الصورة + تصدير PNG بدقة 3x
```

---

## 3.5 مخطط معمارية الذكاء الاصطناعي ومستشار الأداء (`Zero-PII`)

```mermaid
flowchart LR
    Reports["مؤشرات الأداء المجمعة<br/>(مالية، أكاديمية، HR، إشرافية)"] --> Redact["تجريد كامل من البيانات الشخصية<br/>(حذف الأسماء وأرقام الفواتير)"]
    Redact --> HashCache{"هل يوجد كاش مطابق<br/>في ai_report_insight_caches؟"}
    HashCache -- "نعم" --> ReturnCached["إرجاع فوري (0 توكنز)"]
    HashCache -- "لا" --> Failover["MultiProviderRouter<br/>(Gemini -> Gemma 3 -> Groq -> OpenRouter)"]
    Failover --> SaveCache["حفظ JSON المنظم (alerts + quick_wins_ar)<br/>وعرضه في Flutter و /admin/reports"]
```

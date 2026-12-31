<style>
    /* أنماط صفحات المعلم والإشراف، بعد ما انتقلت لقالب الداشبورد نفسه. */
    .hero { padding: clamp(16px, 2.4vw, 24px); background: var(--green-soft); border: 1px solid #B7D1C2; border-radius: 14px; margin-bottom: 16px; }
    .hero p { margin-top: 5px; }
    .stats { margin-top: 14px; display: flex; flex-wrap: wrap; gap: 10px; }
    .stat { min-width: min(130px, 100%); border-radius: 10px; background: var(--bg-card); border: 1px solid var(--border); padding: 8px 14px; }
    .stat strong { font-size: 1.2rem; color: var(--green); display: block; }
    .section-grid { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 14px; margin-top: 12px; }
    .subject-grid { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 9px; margin-top: 12px; }
    .subject { background: var(--bg-cream); border: 1px solid var(--border); border-radius: 10px; padding: 10px; min-width: 0; }
    .subject a { display: inline-block; margin-top: 4px; }
    .button {
        display: inline-flex; align-items: center; justify-content: center; gap: 6px;
        padding: 7px 13px; border-radius: 9px; border: 1px solid var(--border);
        background: var(--bg-card); color: var(--green); font: inherit; font-size: 13px; font-weight: 600;
        text-decoration: none; cursor: pointer;
    }
    .button:hover { background: var(--bg-cream); text-decoration: none; }
    .primary { background: var(--green); border-color: var(--green); color: #fff; }
    .primary:hover { background: var(--green-dark); }
    .teacher-home-hero { padding: clamp(16px, 2vw, 22px); }
    .teacher-home-hero .stats { margin-top: 10px; }
    .teacher-home-sections { grid-template-columns: repeat(auto-fit,minmax(min(100%,430px),1fr)); }
    .teacher-home-sections .subject-grid { grid-template-columns: repeat(auto-fit,minmax(min(100%,230px),1fr)); }
    .teacher-tools { display: grid; grid-template-columns: repeat(auto-fit,minmax(min(100%,185px),1fr)); gap: 7px; margin-block-start: 10px; }
    .teacher-tools .work-card { padding: 8px 10px; min-height: 43px; }
    .teacher-agenda { display: grid; grid-template-columns: repeat(auto-fit,minmax(min(100%,240px),1fr)); gap: 10px; margin-block: 10px 0; }
    .teacher-agenda article p { margin-block: 6px 10px; }
    @media (max-width:520px) { .teacher-agenda, .subject-grid { grid-template-columns: 1fr; } }
    .password { max-width: 460px; margin: auto; }
    form.stack { display: grid; gap: 12px; margin-top: 12px; }
    .errors { color: var(--danger); background: var(--danger-soft); border: 1px solid #F5B7B1; border-radius: 10px; padding: 10px 14px; list-style: none; }
    .people { list-style: none; margin: 0; padding: 0; }
    .people li { display: flex; justify-content: space-between; gap: 16px; padding: 8px 0; border-bottom: 1px solid var(--border); }
    .lesson-form { display: flex; flex-wrap: wrap; align-items: end; gap: 8px; margin-block: 8px; }
    .lesson-people select { width: min(100%, 165px); }
    .lesson-people li { align-items: center; }
    @media (max-width: 480px) { .lesson-people li { flex-wrap: wrap; } .lesson-people select { width: 100%; } }
    .roster-links { display: flex; flex-wrap: wrap; gap: 12px; margin-top: 12px; }
    .tool-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; align-items: start; }
    .form-row { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 10px; }
    .notice { margin-block: 10px; font-weight: 600; color: var(--green); background: var(--green-soft); border: 1px solid #B7D1C2; border-radius: 10px; padding: 10px 14px; }
    .saved-item { padding: 10px 0; border-bottom: 1px solid var(--border); }
    .preline { white-space: pre-line; }
    @media (max-width: 690px) { .tool-grid { grid-template-columns: 1fr; } }
    @media (max-width: 690px) { .section-grid { grid-template-columns: 1fr; } }
</style>

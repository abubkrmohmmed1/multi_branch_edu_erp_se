        .work-section { margin-block: 12px 24px; }
        .work-section h2 { margin-block: 0 10px; }
        .work-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%,245px),1fr)); gap:12px; }
        .work-grid-balanced { grid-template-columns:repeat(2,minmax(0,1fr)); }
        .work-card { display:grid; grid-template-columns:auto minmax(0,1fr) auto; align-content:start; align-items:center; gap:3px 10px; padding:15px; min-width:0; border:1px solid var(--border); border-radius:14px; background:var(--bg-card); color:var(--text); text-decoration:none; text-align:start; box-shadow:0 1px 2px #2235280a; }
        .work-card:hover { background:var(--green-soft); text-decoration:none; border-color:#759687; }
        .work-card:focus-visible, .academic-details summary:focus-visible { outline:3px solid var(--green); outline-offset:3px; }
        .work-card[aria-current] { border-color:var(--green); background:var(--green-soft); }
        .work-card-marker { grid-row:span 2; background:var(--green-soft); color:var(--green); padding:5px 9px; min-width:32px; border-radius:9px; text-align:center; font-weight:700; }
        .work-card[aria-current] .work-card-marker { background:var(--green); color:white; }
        .work-card-title { grid-column:2; font-size:1rem; font-weight:700; color:var(--green); overflow-wrap:anywhere; }
        .work-card-description { grid-column:2; color:var(--text-muted); font-size:.86rem; overflow-wrap:anywhere; }
        .work-card-chevron { grid-area:1 / 3 / span 2; font-size:1.15rem; color:var(--green); line-height:1; }
        .work-back { display:inline-flex; align-items:center; min-height:42px; margin-block-end:8px; }
        .work-context { display:inline-flex; gap:5px; padding:3px 10px; border-radius:8px; border:1px solid var(--border); background:var(--bg-card); font-size:.84rem; }
        @media (max-width:520px) { .work-grid { grid-template-columns:1fr; } }

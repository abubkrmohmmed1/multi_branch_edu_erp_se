<style>
    .expense-section { margin-bottom:14px; }
    .expense-note { font-size:13px; color:var(--text-muted); margin:0 0 12px; }
    .expense-input { border:1px solid var(--border); border-radius:8px; padding:8px; min-height:38px; min-width:0; width:100%; background:#fff; color:var(--text); font:inherit; }
    .expense-fields .field > :is(input,select,textarea) { width:100%; }
    .expense-items { display:grid; gap:9px; margin:10px 0; }
    .expense-line { display:grid; grid-template-columns:minmax(0,2fr) minmax(64px,.6fr) minmax(0,1fr) auto; gap:8px; align-items:end; border-bottom:1px solid var(--border); padding-bottom:9px; }
    .expense-kv dd { margin:0; font-weight:700; overflow-wrap:anywhere; }
    .expense-kv dt { color:var(--text-muted); font-size:12px; }
    @media(min-width: 700px) { .expense-evidence-field { grid-column:span 2; } }
    @media(min-width: 350px) and (max-width: 520px) { .expense-kv { grid-template-columns:repeat(2,minmax(0,1fr)); } }
    @media(max-width: 580px) { .expense-line { grid-template-columns:minmax(0,1fr) minmax(0,1fr); } .expense-line > .field:first-child { grid-column:span 2; } }
</style>

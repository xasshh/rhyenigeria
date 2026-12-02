{{-- The command centre look, shared by the command centre and the call centre. --}}
        <meta name="theme-color" content="#030b07">
        <style>
            .cc { --bg:#030b07; --panel:rgba(8,26,17,.72); --line:rgba(46,204,113,.18); --glow:#2ee59d; --amber:#f2b705; --red:#ff4d4f; --text:#d8f3e3; --dim:#6f9a83;
                  background: radial-gradient(1200px 600px at 70% -10%, rgba(46,229,157,.10), transparent 60%), radial-gradient(900px 500px at -10% 110%, rgba(242,183,5,.06), transparent 60%), var(--bg); color: var(--text); }
            .cc-mono { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-variant-numeric: tabular-nums; }
            .cc-grid { background-image: linear-gradient(var(--line) 1px, transparent 1px), linear-gradient(90deg, var(--line) 1px, transparent 1px); background-size: 48px 48px; opacity: .25; mask-image: radial-gradient(ellipse at center, #000 30%, transparent 80%); animation: cc-drift 40s linear infinite; }
            .cc-scan { background: repeating-linear-gradient(to bottom, rgba(255,255,255,.025) 0 1px, transparent 1px 3px); }
            .cc-scan::after { content: ''; position: absolute; inset: 0; background: linear-gradient(to bottom, transparent, rgba(46,229,157,.06), transparent); height: 18%; animation: cc-sweep 7s linear infinite; }
            .cc-panel { position: relative; background: var(--panel); border: 1px solid var(--line); border-radius: 14px; backdrop-filter: blur(6px); box-shadow: inset 0 0 40px rgba(46,229,157,.04), 0 0 0 1px rgba(0,0,0,.4); }
            .cc-panel::before, .cc-panel::after { content: ''; position: absolute; width: 14px; height: 14px; border-color: var(--glow); opacity: .8; pointer-events: none; }
            .cc-panel::before { top: -1px; left: -1px; border-top: 2px solid; border-left: 2px solid; border-top-left-radius: 14px; }
            .cc-panel::after { bottom: -1px; right: -1px; border-bottom: 2px solid; border-right: 2px solid; border-bottom-right-radius: 14px; }
            .cc-label { font-size: 11px; letter-spacing: .22em; text-transform: uppercase; color: var(--dim); font-weight: 600; }
            .cc-value { text-shadow: 0 0 18px rgba(46,229,157,.35); }
            .cc-bump { animation: cc-bump 1.6s ease-out; }
            .cc-live { box-shadow: 0 0 0 0 rgba(255,77,79,.7); animation: cc-pulse 1.6s infinite; }
            .cc-radar { background: conic-gradient(from 0deg, rgba(46,229,157,.0) 0deg, rgba(46,229,157,.0) 300deg, rgba(46,229,157,.28) 360deg); border-radius: 9999px; animation: cc-spin 6s linear infinite; mix-blend-mode: screen; }
            .cc-rings { background: repeating-radial-gradient(circle, transparent 0 58px, rgba(46,229,157,.10) 58px 59px); border-radius: 9999px; }
            .cc-hud { background: linear-gradient(to bottom, rgba(3,11,7,.85), transparent); }
            .cc-crosshair::before, .cc-crosshair::after { content: ''; position: absolute; background: rgba(46,229,157,.35); }
            .cc-crosshair::before { left: 50%; top: calc(50% - 14px); width: 1px; height: 28px; }
            .cc-crosshair::after { top: 50%; left: calc(50% - 14px); height: 1px; width: 28px; }
            .cc .maplibregl-ctrl-group { background: rgba(4,20,12,.9); border: 1px solid var(--line); }
            .cc .maplibregl-ctrl-group button + button { border-top-color: var(--line); }
            .cc .maplibregl-ctrl-group button .maplibregl-ctrl-icon { filter: invert(1) hue-rotate(180deg) brightness(1.3); }
            .cc .maplibregl-ctrl-attrib { background: rgba(3,11,7,.7); color: var(--dim); }
            .cc .maplibregl-ctrl-attrib a { color: var(--dim); }
            .cc-pop .maplibregl-popup-content { background: #04140c; color: var(--text); border: 1px solid rgba(46,229,157,.6); border-radius: 10px; box-shadow: 0 0 24px rgba(46,229,157,.3); font-family: ui-monospace, Menlo, monospace; font-size: 12px; padding: 10px 12px; }
            .cc-pop .maplibregl-popup-tip { border-top-color: #04140c !important; border-bottom-color: #04140c !important; }
            .cc-pop .maplibregl-popup-close-button { color: var(--dim); font-size: 16px; }
            .cc-pop-title { color: #fff; font-weight: 700; font-size: 13px; text-transform: uppercase; letter-spacing: .06em; }
            .cc-pop-sub { color: var(--dim); margin-top: 2px; }
            .cc-pop-btn { display: inline-block; margin-top: 8px; background: var(--glow); color: #04140c; font-weight: 700; padding: 4px 10px; border-radius: 6px; border: 0; cursor: pointer; }
            .cc-line { stroke-dasharray: 2000; stroke-dashoffset: 2000; animation: cc-draw 2.4s ease-out forwards; filter: drop-shadow(0 0 6px rgba(46,229,157,.8)); }
            .cc-ticker { animation: cc-marquee 60s linear infinite; }
            .cc-caret::after { content: '▌'; animation: cc-blink 1s steps(1) infinite; color: var(--glow); margin-left: 2px; }
            .cc-boot-line { opacity: 0; animation: cc-fade .3s ease-out forwards; }
            @keyframes cc-drift { to { background-position: 48px 48px; } }
            @keyframes cc-sweep { from { top: -20%; } to { top: 110%; } }
            @keyframes cc-bump { 0% { color: #fff; text-shadow: 0 0 28px rgba(46,229,157,1); } 100% { } }
            @keyframes cc-pulse { 70% { box-shadow: 0 0 0 10px rgba(255,77,79,0); } 100% { box-shadow: 0 0 0 0 rgba(255,77,79,0); } }
            @keyframes cc-spin { to { transform: rotate(360deg); } }
            @keyframes cc-draw { to { stroke-dashoffset: 0; } }
            @keyframes cc-marquee { from { transform: translateX(0); } to { transform: translateX(-50%); } }
            @keyframes cc-blink { 50% { opacity: 0; } }
            @keyframes cc-fade { to { opacity: 1; } }
            @media (prefers-reduced-motion: reduce) {
                .cc *, .cc *::before, .cc *::after { animation: none !important; transition: none !important; }
                .cc-line { stroke-dashoffset: 0; }
                .cc-boot-line { opacity: 1; }
            }
        </style>

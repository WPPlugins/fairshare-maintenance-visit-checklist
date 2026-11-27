(function () {
  "use strict";

  const cfg = window.FMVC_CFG || {};
  const app = document.getElementById("fmvc-app");
  const banner = document.getElementById("fmvc-banner");
  const topActions = document.getElementById("fmvc-top-actions");
  const progressBox = document.getElementById("fmvc-progress");
  const progressLabel = document.getElementById("fmvc-progress-label");
  const progressBar = document.getElementById("fmvc-progress-bar");

  let state = null;
  let checklist = null;
  let isBusy = false;
  const pluginNotes = new Map();

  const STATUS_OPTS = ["Yes", "No", "Currently not for updation"];
  const YN_OPTS = ["Yes", "No"];
  const TIMING_OPTS = ["Updated before client changes", "Updated after client changes"];

  function esc(v) {
    return String(v ?? "")
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }

  function safeSheetCell(v) {
    const s = String(v ?? "");
    return /^[=+\-@\t\r]/.test(s) ? "'" + s : s;
  }

  function notify(msg) {
    banner.textContent = msg;
    banner.hidden = false;
  }

  function setBusy(busy) {
    isBusy = busy;
    document.querySelectorAll(".fmvc-upd-btn, .fmvc-toggle-btn, #fmvc-run-auto, #fmvc-crawl-btn, #fmvc-verify-now, #fmvc-refresh").forEach((el) => {
      el.disabled = busy;
    });
  }

  function setProgress(show, label = "", pct = 0) {
    progressBox.hidden = !show;
    if (show) {
      progressLabel.textContent = label;
      progressBar.style.width = `${Math.max(0, Math.min(100, pct))}%`;
    }
  }

  /**
   * Resilient REST fetch with timeout + safe handling for non-JSON 502/504 hosting responses.
   */
  async function api(path, method = "GET", body = null, timeoutMs = 60000) {
    const ctrl = new AbortController();
    const timer = setTimeout(() => ctrl.abort(), timeoutMs);
    try {
      const opts = {
        method,
        headers: {
          "X-WP-Nonce": cfg.nonce,
          "Content-Type": "application/json",
        },
        credentials: "same-origin",
        signal: ctrl.signal,
      };
      if (body !== null) opts.body = JSON.stringify(body);
      const res = await fetch(cfg.restUrl + path, opts);
      const rawText = await res.text();
      let json = null;
      try {
        json = JSON.parse(rawText);
      } catch {
        throw new Error(`Server returned HTTP ${res.status} (non-JSON response). Please wait a few seconds and retry.`);
      }
      if (!res.ok || json.ok === false) {
        throw new Error(json.error || json.message || `Request failed (HTTP ${res.status})`);
      }
      return json.data;
    } catch (err) {
      if (err && err.name === "AbortError") {
        throw new Error("Request timed out on the server. Refresh the list to check status.");
      }
      throw err;
    } finally {
      clearTimeout(timer);
    }
  }

  /**
   * Smooth 3-page batched crawler (uses 100% WordPress HTTP API, zero PHP timeouts, live progress).
   */
  async function runBatchedCrawl(mode, labelPrefix = "Checking pages") {
    setProgress(true, `${labelPrefix}: purging cache & discovering pages…`, 10);
    const init = await api("/crawl-init", "POST", { mode }, 30000);
    const urls = Array.isArray(init.urls) ? init.urls : [];
    const collected = {};
    const batchSize = 3;
    for (let i = 0; i < urls.length; i += batchSize) {
      const chunk = urls.slice(i, i + batchSize);
      const doneCount = Math.min(i + chunk.length, urls.length);
      const pct = Math.round(15 + (doneCount / Math.max(1, urls.length)) * 75);
      setProgress(true, `${labelPrefix}: page ${doneCount} of ${urls.length}…`, pct);
      const step = await api("/crawl-step", "POST", { urls: chunk }, 35000);
      Object.assign(collected, step.pages || {});
    }
    setProgress(true, `${labelPrefix}: comparing totals…`, 95);
    return await api("/crawl-finish", "POST", { mode, pages: collected }, 25000);
  }

  function selectToneClass(val) {
    if (val === "Yes") return "fmvc-select-yes";
    if (val === "No") return "fmvc-select-no";
    return "fmvc-select-neutral";
  }

  function applySelectTone(el) {
    if (!el) return;
    el.classList.remove("fmvc-select-yes", "fmvc-select-no", "fmvc-select-neutral");
    el.classList.add(selectToneClass(el.value));
  }

  function selectHtml(id, options, current, ariaLabel, extraAttr = "", colorCoded = true) {
    const tone = colorCoded ? " " + selectToneClass(current) : "";
    return `<select class="fmvc-select${tone}" id="${id}" aria-label="${esc(ariaLabel)}" ${extraAttr}>${options
      .map((o) => `<option value="${esc(o)}"${o === current ? " selected" : ""}>${esc(o)}</option>`)
      .join("")}</select>`;
  }

  function setPluginNote(name, note) {
    if (note) pluginNotes.set(name, note);
    else pluginNotes.delete(name);
    checklist.comments = Array.from(pluginNotes.entries()).map(([k, v]) => `${k}: ${v}`).join(" | ");
  }

  function initChecklist(data) {
    const saved = data.saved || {};
    const pluginStatuses = {};
    for (const p of data.plugins) {
      const prev = saved.pluginStatuses ? saved.pluginStatuses[p.name] : null;
      if (!p.updateAvailable) {
        pluginStatuses[p.name] = prev === "Yes" ? "Yes" : "Currently not for updation";
      } else {
        pluginStatuses[p.name] = prev || "No";
      }
    }
    checklist = {
      date: data.date || cfg.today,
      codeRun: saved.codeRun === "Yes" ? "Yes" : "",
      ignoreMinorText: typeof saved.ignoreMinorText === "boolean" ? saved.ignoreMinorText : true,
      coreStatus: data.core.updateAvailable ? (saved.coreStatus || "No") : (saved.coreStatus === "Yes" ? "Yes" : "Currently not for updation"),
      themeStatus: data.theme.updateAvailable ? (saved.themeStatus || "No") : (saved.themeStatus === "Yes" ? "Yes" : "Currently not for updation"),
      userCheck: saved.userCheck || "No",
      emailUpdated: saved.emailUpdated || "No",
      uncheckRegister: data.usersCanRegister ? "No" : "Yes",
      postCheck: saved.postCheck || "No",
      categoryCheck: saved.categoryCheck || "No",
      passwordChange: saved.passwordChange || "No",
      comments: saved.comments || "",
      logSavedToday: Boolean(saved.logSavedToday),
      pluginStatuses,
    };
  }

  async function saveChecklist() {
    try {
      await api("/checklist", "POST", checklist, 15000);
    } catch {
      // ignore transient save error
    }
  }

  function renderLastMaintenanceCard(lm) {
    if (!lm || !lm.entry) {
      return `<p class="fmvc-muted" style="margin:0 0 12px">No previous maintenance logged yet. This will be your first recorded visit.</p>`;
    }
    const e = lm.entry;
    const b = e.before || {};
    const a = e.after || {};
    const daysText = lm.daysSince === null ? "" : lm.daysSince === 0 ? "today" : `${lm.daysSince} day${lm.daysSince === 1 ? "" : "s"} ago`;
    const dueTone = lm.daysSince !== null && lm.daysSince >= 60 ? "fmvc-pill-red" : "fmvc-pill-green";
    return `
      <div class="fmvc-check-card" style="margin-bottom:14px">
        <div class="fmvc-inline" style="justify-content:space-between">
          <strong>Last Maintenance Visit</strong>
          <span class="fmvc-pill ${dueTone}">${esc(daysText || e.dateTime)}</span>
        </div>
        <div class="fmvc-muted">
          <strong>${esc(e.dateTime)}</strong> by <strong>${esc(e.name)}</strong> · ${esc(e.timing)}<br>
          Snapshot: Pages ${b.pages ?? 0}→${a.pages ?? 0} · Sections ${b.sections ?? 0}→${a.sections ?? 0} · Images ${b.images ?? 0}→${a.images ?? 0} · Links ${b.hyperlinks ?? 0}→${a.hyperlinks ?? 0}
        </div>
      </div>
    `;
  }

  function renderStepper(d, c) {
    const hasBaseline = Boolean(d.beforeCrawl && d.beforeCrawl.totals);
    const coreThemeDone = !d.core.updateAvailable && !d.theme.updateAvailable;
    const pluginsLeft = d.plugins.filter((p) => p.updateAvailable).length;
    const secDone = !d.usersCanRegister && c.userCheck === "Yes" && c.postCheck === "Yes" && c.categoryCheck === "Yes";

    const steps = [
      { label: "1. Baseline", done: hasBaseline },
      { label: "2. Core & Theme", done: coreThemeDone },
      { label: pluginsLeft ? `3. Plugins (${pluginsLeft} left)` : "3. Plugins", done: pluginsLeft === 0 },
      { label: "4. Users & Content", done: secDone },
      { label: "5. Log Book", done: Boolean(c.logSavedToday) },
    ];

    return `
      <div class="fmvc-inline" style="margin-top:12px;gap:6px" aria-label="Maintenance progress">
        ${steps
          .map(
            (s) =>
              `<span class="fmvc-pill ${s.done ? "fmvc-pill-green" : ""}">${s.done ? "✓ " : ""}${esc(s.label)}</span>`
          )
          .join("")}
      </div>
    `;
  }

  function renderPluginStateCell(p, idx) {
    const badge = p.active
      ? `<span class="fmvc-pill fmvc-pill-green">Active</span>`
      : `<span class="fmvc-pill fmvc-pill-red">Deactivated</span>`;
    const isSelf = p.file && p.file.includes("fairshare-maintenance-visit-checklist");
    const toggleBtn = isSelf
      ? ""
      : `<button type="button" class="fmvc-btn fmvc-btn-sm fmvc-toggle-btn" data-file="${esc(p.file)}" data-name="${esc(p.name)}" data-idx="${idx}" data-next="${p.active ? "0" : "1"}">${p.active ? "Deactivate" : "Activate"}</button>`;
    return `<div class="fmvc-inline">${badge}${toggleBtn}</div>`;
  }

  function renderBeforeAfterTable(before, after, cmp) {
    if (!before || !before.totals) {
      return `<p class="fmvc-muted">No baseline captured for today's visit yet. Click <strong>Crawl Before Baseline</strong> (or click <strong>Auto-Update Plugins 1-by-1</strong> to capture automatically before updating).</p>`;
    }

    const metrics = [
      ["okPages", "Reachable Pages", true],
      ["sections", "Sections", true],
      ["menuLinks", "Menu Links", true],
      ["hyperlinks", "Hyperlinks", true],
      ["images", "Images", true],
      ["words", "Visible Words", false],
      ["chars", "Visible Characters", false],
    ];

    const wLim = cmp && cmp.limits ? cmp.limits.words : 10;
    const cLim = cmp && cmp.limits ? cmp.limits.chars : 60;

    const rows = metrics
      .map(([k, label, isStrict]) => {
        const bVal = Number(before.totals[k] ?? 0);
        const aVal = after && after.totals ? Number(after.totals[k] ?? 0) : null;
        const diff = aVal === null ? null : aVal - bVal;
        const absDiff = diff === null ? 0 : Math.abs(diff);
        const diffStr = diff === null ? "—" : diff === 0 ? "0" : (diff > 0 ? `+${diff}` : String(diff));

        let statusPill = `<span class="fmvc-muted">Waiting for After crawl</span>`;
        if (diff !== null) {
          if (diff === 0) {
            statusPill = `<span class="fmvc-pill fmvc-pill-green">Equal</span>`;
          } else if (!isStrict && checklist.ignoreMinorText && ((k === "words" && absDiff <= wLim) || (k === "chars" && absDiff <= cLim))) {
            statusPill = `<span class="fmvc-pill fmvc-pill-green">OK (minor jitter ignored)</span>`;
          } else {
            statusPill = `<span class="fmvc-pill fmvc-pill-red">Changed</span>`;
          }
        }
        return `<tr>
          <td><strong>${esc(label)}</strong></td>
          <td>${bVal}</td>
          <td>${aVal === null ? "—" : aVal}</td>
          <td>${diffStr}</td>
          <td>${statusPill}</td>
        </tr>`;
      })
      .join("");

    const pageRows = (before.pages || [])
      .map((bp, i) => {
        const ap = after && after.pages ? after.pages[i] : null;
        return `<tr>
          <td><code>${esc(bp.path)}</code></td>
          <td>${bp.http}${ap ? " → " + ap.http : ""}</td>
          <td>${bp.sections}${ap ? " → " + ap.sections : ""}</td>
          <td>${bp.menuLinks}${ap ? " → " + ap.menuLinks : ""}</td>
          <td>${bp.hyperlinks}${ap ? " → " + ap.hyperlinks : ""}</td>
          <td>${bp.images}${ap ? " → " + ap.images : ""}</td>
          <td>${bp.words}${ap ? " → " + ap.words : ""}</td>
          <td>${bp.chars}${ap ? " → " + ap.chars : ""}</td>
        </tr>`;
      })
      .join("");

    const mismatchBar =
      cmp && !cmp.equal
        ? `<div class="fmvc-banner" style="margin-top:10px">
            <strong>Difference detected:</strong> ${esc(cmp.summary)}
            <div style="margin-top:8px">
              <button type="button" class="fmvc-btn" id="fmvc-accept-baseline">I checked the live site &amp; it looks fine — Set After as New Baseline</button>
            </div>
          </div>`
        : "";

    return `
      <div class="fmvc-table-wrap">
        <table class="fmvc-table">
          <thead>
            <tr>
              <th>Website Metric</th>
              <th>Before (${esc(before.crawledAt)} UTC)</th>
              <th>After (${after ? esc(after.crawledAt) + " UTC" : "Not run yet"})</th>
              <th>Difference</th>
              <th>Status</th>
            </tr>
          </thead>
          <tbody>${rows}</tbody>
        </table>
      </div>
      ${mismatchBar}
      <details style="margin-top:10px">
        <summary style="cursor:pointer;font-size:12.5px;color:#52525b">View per-page Before → After breakdown (${(before.pages || []).length} pages)</summary>
        <div class="fmvc-table-wrap" style="margin-top:8px">
          <table class="fmvc-table">
            <thead><tr><th>Page</th><th>HTTP</th><th>Sections</th><th>Menu</th><th>Links</th><th>Images</th><th>Words</th><th>Chars</th></tr></thead>
            <tbody>${pageRows}</tbody>
          </table>
        </div>
      </details>
    `;
  }

  function renderLogBookTable(logs) {
    if (!logs || logs.length === 0) {
      return `<p class="fmvc-muted">No log book entries saved yet. Fill in your name and click <strong>Save Entry to Log Book</strong> after finishing maintenance.</p>`;
    }
    return `
      <div class="fmvc-table-wrap">
        <table class="fmvc-table">
          <thead>
            <tr>
              <th>Date &amp; Time</th>
              <th>Name</th>
              <th>Timing</th>
              <th>Before → After (Pages · Sections · Images · Hyperlinks)</th>
              <th>Notes</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
            ${logs
              .map((l) => {
                const b = l.before || {};
                const a = l.after || {};
                const summary = `Pages: ${b.pages ?? 0}→${a.pages ?? 0} · Sections: ${b.sections ?? 0}→${a.sections ?? 0} · Images: ${b.images ?? 0}→${a.images ?? 0} · Links: ${b.hyperlinks ?? 0}→${a.hyperlinks ?? 0}`;
                return `<tr>
                  <td><strong>${esc(l.dateTime)}</strong></td>
                  <td>${esc(l.name)}</td>
                  <td><span class="fmvc-pill">${esc(l.timing)}</span></td>
                  <td><span class="fmvc-muted">${esc(summary)}</span></td>
                  <td>${esc(l.notes || "—")}</td>
                  <td><button type="button" class="fmvc-btn fmvc-btn-sm fmvc-del-log" data-id="${esc(l.id)}">Remove</button></td>
                </tr>`;
              })
              .join("")}
          </tbody>
        </table>
      </div>
    `;
  }

  function render() {
    const d = state;
    const c = checklist;
    const unlocked = c.codeRun === "Yes";
    app.setAttribute("aria-busy", "false");
    topActions.hidden = !unlocked;

    if (!unlocked) {
      app.innerHTML = `
        <section class="fmvc-box" style="max-width:680px">
          <div class="fmvc-box-head">
            <h2>Start Periodic Maintenance Session</h2>
          </div>
          ${renderLastMaintenanceCard(d.lastMaintenance)}
          <p style="font-size:15px;font-weight:600;margin:0 0 8px">Did you run the code as per the video?</p>
          <p class="fmvc-muted" style="margin:0 0 16px">Clicking <strong>Yes</strong> will automatically refresh the latest WordPress Core, Theme &amp; Plugin updates and capture a fresh Before baseline for today's visit.</p>
          <div class="fmvc-inline">
            <button type="button" class="fmvc-btn fmvc-btn-yes" id="fmvc-code-yes">Yes, I ran the code</button>
            <button type="button" class="fmvc-btn fmvc-btn-no" id="fmvc-code-no">No, not yet</button>
          </div>
        </section>
      `;
      document.getElementById("fmvc-code-yes").addEventListener("click", async () => {
        const yesBtn = document.getElementById("fmvc-code-yes");
        yesBtn.disabled = true;
        setProgress(true, "Starting fresh session: refreshing WordPress updates…", 35);
        try {
          state = await api("/start-session", "POST");
          initChecklist(state);
          const b = await runBatchedCrawl("before", "Capturing Before baseline");
          state.beforeCrawl = b.beforeCrawl;
          state.afterCrawl = null;
          state.compare = null;
          render();
          notify("Session started! Latest updates refreshed and today's Before baseline captured.");
        } catch (e) {
          notify("Could not start session: " + e.message);
          yesBtn.disabled = false;
        } finally {
          setProgress(false);
        }
      });
      document.getElementById("fmvc-code-no").addEventListener("click", () => {
        notify("Please run the code as per the video first, then click 'Yes, I ran the code' to begin.");
      });
      return;
    }

    const activeCount = d.plugins.filter((p) => p.active).length;
    const inactiveCount = d.plugins.length - activeCount;
    const updatablePlugins = d.plugins.filter((p) => p.updateAvailable).length;

    app.innerHTML = `
      <!-- SESSION STATUS & PROGRESS STEPPER -->
      <section class="fmvc-box" style="padding:12px 16px">
        <div class="fmvc-inline" style="justify-content:space-between">
          <div class="fmvc-inline">
            <strong>Session:</strong> <span class="fmvc-pill fmvc-pill-green">Active (${esc(c.date)})</span>
            ${d.lastMaintenance && d.lastMaintenance.entry ? `<span class="fmvc-muted">· Previous visit: ${esc(d.lastMaintenance.entry.dateTime)} (${esc(d.lastMaintenance.entry.name)})</span>` : ""}
            <label style="display:inline-flex;align-items:center;gap:6px;margin-left:10px;font-size:12.5px;cursor:pointer">
              <input type="checkbox" id="fmvc-ignore-minor"${c.ignoreMinorText ? " checked" : ""}>
              Ignore minor text jitter (&le;10 words / &le;60 chars or 1%)
            </label>
          </div>
          <button type="button" class="fmvc-btn" id="fmvc-lock-gate">Start New Session</button>
        </div>
        ${renderStepper(d, c)}
      </section>

      <!-- STEP 1: BEFORE VS AFTER WEBSITE NUMBERS -->
      <section class="fmvc-box">
        <div class="fmvc-box-head">
          <h2>Step 1 · Website Numbers (Before vs After)</h2>
          <div class="fmvc-inline">
            <span class="fmvc-pill ${d.isSsl ? "fmvc-pill-green" : "fmvc-pill-red"}">${d.isSsl ? "HTTPS OK" : "No HTTPS"}</span>
            <span class="fmvc-pill ${d.blogPublic ? "fmvc-pill-green" : "fmvc-pill-red"}">${d.blogPublic ? "Google Indexing ON" : "Google Indexing BLOCKED"}</span>
            <button type="button" class="fmvc-btn" id="fmvc-verify-now">Run After Crawl &amp; Compare</button>
          </div>
        </div>
        <div id="fmvc-baseline-box">${renderBeforeAfterTable(d.beforeCrawl, d.afterCrawl, d.compare)}</div>
      </section>

      <!-- STEP 2: WORDPRESS CORE UPDATE -->
      <section class="fmvc-box">
        <div class="fmvc-box-head">
          <h2>Step 2 · WordPress Core Update</h2>
        </div>
        <div class="fmvc-table-wrap">
          <table class="fmvc-table">
            <thead><tr><th>Installed Version</th><th>Latest Version</th><th>Action</th><th>Sheet Status</th></tr></thead>
            <tbody>
              <tr>
                <td><strong>WordPress ${esc(d.core.version)}</strong></td>
                <td>${d.core.updateAvailable ? "<strong>" + esc(d.core.latestVersion) + "</strong> (Update available)" : "Up to date"}</td>
                <td><a class="fmvc-btn" href="update-core.php" target="_blank" rel="noopener">Open WP Core Update</a></td>
                <td>${selectHtml("fmvc-core-status", STATUS_OPTS, c.coreStatus, "WordPress core update status")}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>

      <!-- STEP 3: ACTIVE THEME UPDATE -->
      <section class="fmvc-box">
        <div class="fmvc-box-head">
          <h2>Step 3 · Active Theme Update</h2>
        </div>
        <div class="fmvc-table-wrap">
          <table class="fmvc-table">
            <thead><tr><th>Active Theme</th><th>Version</th><th>Action</th><th>Sheet Status</th><th>Verification</th></tr></thead>
            <tbody>
              <tr>
                <td><strong>${esc(d.theme.activeName)}</strong></td>
                <td id="fmvc-ver-theme">${esc(d.theme.version)} ${d.theme.updateAvailable ? "→ <strong>" + esc(d.theme.latestVersion) + "</strong>" : "(Up to date)"}</td>
                <td id="fmvc-act-theme">${
                  d.theme.updateAvailable
                    ? `<button type="button" class="fmvc-btn fmvc-btn-dark fmvc-upd-btn" data-type="theme" data-target="${esc(d.theme.activeSlug)}" data-name="${esc(d.theme.activeName)}">Update Theme &amp; Verify</button>`
                    : `<span class="fmvc-pill fmvc-pill-green">Up to date</span>`
                }</td>
                <td>${selectHtml("fmvc-theme-status", STATUS_OPTS, c.themeStatus, "Theme update status")}</td>
                <td id="fmvc-res-theme" class="fmvc-muted">—</td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>

      <!-- STEP 4: PLUGINS ONLY -->
      <section class="fmvc-box">
        <div class="fmvc-box-head">
          <h2>Step 4 · Plugins (${d.plugins.length} total · ${activeCount} active · ${inactiveCount} deactivated · ${updatablePlugins} update${updatablePlugins === 1 ? "" : "s"} waiting)</h2>
          <span class="fmvc-muted">Active plugins automatically stay active after updating.</span>
        </div>
        <div class="fmvc-table-wrap">
          <table class="fmvc-table">
            <thead>
              <tr>
                <th>Plugin Name</th>
                <th>Plugin State</th>
                <th>Version</th>
                <th>Update</th>
                <th>Sheet Status</th>
                <th>Verification Result</th>
              </tr>
            </thead>
            <tbody>
              ${d.plugins
                .map(
                  (p, idx) => `
                <tr>
                  <td><strong>${esc(p.name)}</strong></td>
                  <td id="fmvc-state-${idx}">${renderPluginStateCell(p, idx)}</td>
                  <td id="fmvc-ver-${idx}">${esc(p.version)} ${p.updateAvailable ? "→ <strong>" + esc(p.latestVersion) + "</strong>" : "(Up to date)"}</td>
                  <td id="fmvc-act-${idx}">${
                    p.updateAvailable
                      ? `<button type="button" class="fmvc-btn fmvc-btn-dark fmvc-upd-btn" data-type="plugin" data-target="${esc(p.file)}" data-name="${esc(p.name)}" data-idx="${idx}">Update &amp; Verify</button>`
                      : `<span class="fmvc-pill fmvc-pill-green">Up to date</span>`
                  }</td>
                  <td>${selectHtml(`fmvc-plug-${idx}`, STATUS_OPTS, c.pluginStatuses[p.name] || "Currently not for updation", `${p.name} update status`, `data-plugin-name="${esc(p.name)}"`)}</td>
                  <td id="fmvc-res-${idx}" class="fmvc-muted">—</td>
                </tr>`
                )
                .join("")}
            </tbody>
          </table>
        </div>
      </section>

      <!-- STEP 5: EMAIL, REGISTRATION & PASSWORD -->
      <section class="fmvc-box">
        <div class="fmvc-box-head">
          <h2>Step 5 · Email, Registration &amp; Password</h2>
        </div>
        <div class="fmvc-row-grid">
          <div class="fmvc-check-card">
            <label for="fmvc-admin-email">Update WP Email ID</label>
            <div class="fmvc-inline">
              <input type="email" class="fmvc-input" id="fmvc-admin-email" value="${esc(d.adminEmail)}" style="flex:1;min-width:180px">
              <button type="button" class="fmvc-btn fmvc-btn-dark" id="fmvc-save-email">Update Email</button>
            </div>
            <div class="fmvc-inline">
              <span class="fmvc-muted">Sheet status:</span>
              ${selectHtml("fmvc-email-status", YN_OPTS, c.emailUpdated, "Update WP email id status")}
            </div>
          </div>

          <div class="fmvc-check-card">
            <label>Uncheck User Creation (Anyone Can Register)</label>
            <div class="fmvc-inline">
              <span class="fmvc-pill ${d.usersCanRegister ? "fmvc-pill-red" : "fmvc-pill-green"}">${d.usersCanRegister ? "CHECKED (Risk)" : "UNCHECKED (Safe)"}</span>
              <span class="fmvc-muted">Role: ${esc(d.defaultRole)}</span>
              ${d.usersCanRegister ? `<button type="button" class="fmvc-btn fmvc-btn-yes" id="fmvc-uncheck-reg">Uncheck Now</button>` : ""}
            </div>
            <div class="fmvc-inline">
              <span class="fmvc-muted">Sheet status:</span>
              ${selectHtml("fmvc-reg-status", YN_OPTS, c.uncheckRegister, "Uncheck user creation status")}
            </div>
          </div>

          <div class="fmvc-check-card">
            <label>WP Password Change?</label>
            <div class="fmvc-inline">
              <a class="fmvc-btn" href="${esc(cfg.profileUrl)}" target="_blank" rel="noopener">Open Profile Password</a>
              <span class="fmvc-muted">Changed:</span>
              ${selectHtml("fmvc-pass-status", YN_OPTS, c.passwordChange, "WP password change status")}
            </div>
          </div>
        </div>
      </section>

      <!-- STEP 6: USERS -->
      <section class="fmvc-box">
        <div class="fmvc-box-head">
          <h2>Step 6 · Users (${d.users.length})</h2>
          <div class="fmvc-inline">
            <span class="fmvc-muted">User check &amp; update:</span>
            ${selectHtml("fmvc-user-status", YN_OPTS, c.userCheck, "User check and update status")}
            <button type="button" class="fmvc-btn fmvc-btn-yes" id="fmvc-mark-users">Mark Checked (Yes)</button>
          </div>
        </div>
        <div class="fmvc-table-wrap">
          <table class="fmvc-table">
            <thead><tr><th>Username</th><th>Email</th><th>Role</th><th>Registered</th><th>Flags</th><th>Action</th></tr></thead>
            <tbody>${d.users
              .map(
                (u) => `<tr>
                  <td><strong>${esc(u.login)}</strong>${u.isSelf ? " (you)" : ""}</td>
                  <td>${esc(u.email || "(empty)")}</td>
                  <td>${esc(u.role)}</td>
                  <td>${esc(u.registered)}</td>
                  <td>${u.flags.length ? u.flags.map((f) => `<span class="fmvc-pill fmvc-pill-red">${esc(f)}</span>`).join(" ") : `<span class="fmvc-pill fmvc-pill-green">OK</span>`}</td>
                  <td>${!u.isSelf && !u.isAdmin ? `<button type="button" class="fmvc-btn fmvc-btn-no fmvc-btn-sm fmvc-del-user" data-id="${u.id}" data-login="${esc(u.login)}">Delete</button>` : `<span class="fmvc-muted">${u.isAdmin ? "Admin (protected)" : "—"}</span>`}</td>
                </tr>`
              )
              .join("")}</tbody>
          </table>
        </div>
      </section>

      <!-- STEP 7: POSTS & CATEGORIES -->
      <section class="fmvc-box">
        <div class="fmvc-box-head">
          <h2>Step 7 · Recent Posts (${d.posts.length}) &amp; Categories (${d.categories.length})</h2>
          <div class="fmvc-inline">
            <span class="fmvc-muted">Posts checked:</span>
            ${selectHtml("fmvc-post-status", YN_OPTS, c.postCheck, "Post check status")}
            <span class="fmvc-muted">Categories checked:</span>
            ${selectHtml("fmvc-cat-status", YN_OPTS, c.categoryCheck, "Post category check status")}
            <button type="button" class="fmvc-btn fmvc-btn-yes" id="fmvc-mark-posts-cats">Mark Both Checked (Yes)</button>
          </div>
        </div>
        <div class="fmvc-row-grid">
          <div class="fmvc-table-wrap">
            <table class="fmvc-table">
              <thead><tr><th>Recent Post</th><th>Status</th><th>Date</th><th>Action</th></tr></thead>
              <tbody>${
                d.posts.length === 0
                  ? `<tr><td colspan="4" class="fmvc-muted">No posts found.</td></tr>`
                  : d.posts
                      .map(
                        (p) => `<tr>
                          <td><strong>${esc(p.title)}</strong><br><span class="fmvc-muted">${esc(p.author)} · ${esc(p.categories || "Uncategorized")}</span></td>
                          <td>${esc(p.status)}</td>
                          <td>${esc(p.date)}</td>
                          <td><button type="button" class="fmvc-btn fmvc-btn-no fmvc-btn-sm fmvc-trash-post" data-id="${p.id}">Trash</button></td>
                        </tr>`
                      )
                      .join("")
              }</tbody>
            </table>
          </div>
          <div class="fmvc-table-wrap">
            <table class="fmvc-table">
              <thead><tr><th>Category</th><th>Posts</th><th>Action</th></tr></thead>
              <tbody>${d.categories
                .map(
                  (cat) => `<tr>
                    <td><strong>${esc(cat.name)}</strong> <span class="fmvc-muted">(${esc(cat.slug)})</span></td>
                    <td>${cat.count}</td>
                    <td>${!cat.isDefault ? `<button type="button" class="fmvc-btn fmvc-btn-no fmvc-btn-sm fmvc-del-cat" data-id="${cat.id}" data-name="${esc(cat.name)}">Delete</button>` : `<span class="fmvc-muted">Default</span>`}</td>
                  </tr>`
                )
                .join("")}</tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- STEP 8: PERMANENT MAINTENANCE LOG BOOK -->
      <section class="fmvc-box">
        <div class="fmvc-box-head">
          <h2>Step 8 · Maintenance Log Book (${(d.logbook || []).length} permanent entries)</h2>
          <button type="button" class="fmvc-btn" id="fmvc-export-logbook">Export Log Book CSV</button>
        </div>
        <div class="fmvc-row-grid" style="margin-bottom:14px">
          <div class="fmvc-check-card">
            <label for="fmvc-log-name">Technician Name</label>
            <input type="text" class="fmvc-input" id="fmvc-log-name" value="${esc(cfg.userName || "")}" placeholder="Your name">
          </div>
          <div class="fmvc-check-card">
            <label for="fmvc-log-dt">Date &amp; Time</label>
            <input type="datetime-local" class="fmvc-input" id="fmvc-log-dt" value="${esc(cfg.nowDateTime || "")}">
          </div>
          <div class="fmvc-check-card">
            <label for="fmvc-log-timing">Client Changes Timing</label>
            ${selectHtml("fmvc-log-timing", TIMING_OPTS, TIMING_OPTS[0], "Updated before or after client changes", "", false)}
          </div>
        </div>
        <div class="fmvc-inline" style="margin-bottom:14px">
          <input type="text" class="fmvc-input" id="fmvc-log-notes" value="${esc(c.comments)}" placeholder="Optional note (Before/After pages, sections, images & hyperlinks are recorded automatically)" style="flex:1;min-width:260px">
          <button type="button" class="fmvc-btn fmvc-btn-yes" id="fmvc-save-log">Save Entry to Log Book</button>
        </div>
        <div id="fmvc-logbook-list">${renderLogBookTable(d.logbook || [])}</div>
      </section>

      <!-- STEP 9: COMMENTS & SHEET EXPORT -->
      <section class="fmvc-box">
        <div class="fmvc-box-head">
          <h2>Step 9 · Comments &amp; Export to Google Sheets</h2>
          <div class="fmvc-inline">
            <button type="button" class="fmvc-btn" id="fmvc-copy-tsv">Copy for Google Sheets</button>
            <button type="button" class="fmvc-btn fmvc-btn-dark" id="fmvc-save-btn">Save Checklist</button>
          </div>
        </div>
        <label class="screen-reader-text" for="fmvc-comments">Maintenance comments</label>
        <textarea class="fmvc-textarea" id="fmvc-comments" placeholder="Any notes about broken plugins, removed spam, or skipped updates…">${esc(c.comments)}</textarea>
      </section>
    `;

    bindEvents();
  }

  function bindToggleHandlers() {
    document.querySelectorAll(".fmvc-toggle-btn").forEach((btn) => {
      btn.addEventListener("click", async () => {
        if (isBusy) return;
        const idx = Number(btn.dataset.idx);
        const file = btn.dataset.file;
        const name = btn.dataset.name;
        const nextActive = btn.dataset.next === "1";
        setBusy(true);
        btn.textContent = nextActive ? "Activating…" : "Deactivating…";
        try {
          const res = await api("/toggle-plugin", "POST", { plugin: file, active: nextActive });
          if (state.plugins[idx]) {
            state.plugins[idx].active = Boolean(res.active);
            const stateCell = document.getElementById(`fmvc-state-${idx}`);
            if (stateCell) {
              stateCell.innerHTML = renderPluginStateCell(state.plugins[idx], idx);
              bindToggleHandlers();
            }
          }
          notify(`${name} is now ${res.active ? "Active" : "Deactivated"}.`);
        } catch (e) {
          notify(`Could not toggle ${name}: ${e.message}`);
          render();
        } finally {
          setBusy(false);
        }
      });
    });
  }

  function bindEvents() {
    document.getElementById("fmvc-lock-gate")?.addEventListener("click", async () => {
      if (!window.confirm("Start a brand new maintenance session? Your permanent Log Book will NOT be deleted.")) return;
      state = await api("/reset-session", "POST");
      initChecklist(state);
      render();
      notify("Session reset. Confirm pre-flight to start a fresh visit.");
    });

    document.getElementById("fmvc-ignore-minor")?.addEventListener("change", async (ev) => {
      checklist.ignoreMinorText = Boolean(ev.target.checked);
      await saveChecklist();
      await loadState();
      notify(checklist.ignoreMinorText ? "Minor text jitter tolerance enabled (<=10 words / <=60 chars or 1%)." : "Strict 0-character tolerance enabled.");
    });

    const mapSelect = (id, key) => {
      const el = document.getElementById(id);
      if (el) {
        el.addEventListener("change", () => {
          checklist[key] = el.value;
          applySelectTone(el);
          saveChecklist();
        });
      }
    };
    mapSelect("fmvc-core-status", "coreStatus");
    mapSelect("fmvc-theme-status", "themeStatus");
    mapSelect("fmvc-email-status", "emailUpdated");
    mapSelect("fmvc-reg-status", "uncheckRegister");
    mapSelect("fmvc-pass-status", "passwordChange");
    mapSelect("fmvc-user-status", "userCheck");
    mapSelect("fmvc-post-status", "postCheck");
    mapSelect("fmvc-cat-status", "categoryCheck");

    document.querySelectorAll("select[data-plugin-name]").forEach((sel) => {
      sel.addEventListener("change", () => {
        checklist.pluginStatuses[sel.dataset.pluginName] = sel.value;
        applySelectTone(sel);
        saveChecklist();
      });
    });

    bindToggleHandlers();

    const commentsEl = document.getElementById("fmvc-comments");
    if (commentsEl) commentsEl.addEventListener("input", () => { checklist.comments = commentsEl.value; });

    document.getElementById("fmvc-save-btn")?.addEventListener("click", async () => {
      await saveChecklist();
      notify("Checklist saved.");
    });

    document.getElementById("fmvc-verify-now")?.addEventListener("click", async () => {
      if (isBusy) return;
      setBusy(true);
      try {
        const v = await runBatchedCrawl("after", "Verifying website");
        state.beforeCrawl = v.beforeCrawl;
        state.afterCrawl = v.afterCrawl;
        state.compare = v.compare;
        render();
        notify(v.compare.summary);
      } catch (e) {
        notify("Verify failed: " + e.message);
      } finally {
        setBusy(false);
        setProgress(false);
      }
    });

    document.getElementById("fmvc-accept-baseline")?.addEventListener("click", async () => {
      try {
        const res = await api("/accept-after-as-baseline", "POST");
        state.beforeCrawl = res.beforeCrawl;
        state.afterCrawl = res.afterCrawl;
        state.compare = res.compare;
        render();
        notify("Accepted current site counts as the new Before baseline.");
      } catch (e) {
        notify("Failed: " + e.message);
      }
    });

    document.querySelectorAll(".fmvc-upd-btn").forEach((btn) => {
      btn.addEventListener("click", async () => {
        if (isBusy) return;
        setBusy(true);
        try {
          await runSingleUpdate(btn.dataset.type, btn.dataset.target, btn.dataset.name, btn.dataset.idx);
        } finally {
          setBusy(false);
          setProgress(false);
        }
      });
    });

    document.getElementById("fmvc-save-email")?.addEventListener("click", async () => {
      const email = document.getElementById("fmvc-admin-email").value.trim();
      try {
        await api("/fix-setting", "POST", { action: "update_email", email });
        state.adminEmail = email;
        checklist.emailUpdated = "Yes";
        await saveChecklist();
        notify(`WP admin email updated to ${email}.`);
        render();
      } catch (e) {
        notify("Email update failed: " + e.message);
      }
    });

    document.getElementById("fmvc-uncheck-reg")?.addEventListener("click", async () => {
      try {
        await api("/fix-setting", "POST", { action: "uncheck_registration" });
        state.usersCanRegister = false;
        checklist.uncheckRegister = "Yes";
        await saveChecklist();
        notify('"Anyone can register" has been unchecked.');
        render();
      } catch (e) {
        notify("Failed: " + e.message);
      }
    });

    document.getElementById("fmvc-mark-users")?.addEventListener("click", async () => {
      checklist.userCheck = "Yes";
      await saveChecklist();
      render();
      notify("Users check marked Yes.");
    });

    document.getElementById("fmvc-mark-posts-cats")?.addEventListener("click", async () => {
      checklist.postCheck = "Yes";
      checklist.categoryCheck = "Yes";
      await saveChecklist();
      render();
      notify("Posts & Categories marked Yes.");
    });

    document.getElementById("fmvc-save-log")?.addEventListener("click", async () => {
      const name = document.getElementById("fmvc-log-name").value.trim();
      const dateTime = document.getElementById("fmvc-log-dt").value.trim();
      const timing = document.getElementById("fmvc-log-timing").value;
      const notes = document.getElementById("fmvc-log-notes").value.trim();
      if (!name) {
        notify("Please enter your name before saving to the Log Book.");
        return;
      }
      try {
        const logs = await api("/logbook", "POST", { name, dateTime, timing, notes });
        state.logbook = logs;
        checklist.logSavedToday = true;
        await saveChecklist();
        render();
        notify(`Saved permanent Log Book entry for ${name} (${timing}).`);
      } catch (e) {
        notify("Log Book save failed: " + e.message);
      }
    });

    document.querySelectorAll(".fmvc-del-log").forEach((b) => {
      b.addEventListener("click", async () => {
        if (!window.confirm("Remove this Log Book entry?")) return;
        const logs = await api(`/logbook/${encodeURIComponent(b.dataset.id)}`, "DELETE");
        state.logbook = logs;
        render();
      });
    });

    document.getElementById("fmvc-export-logbook")?.addEventListener("click", exportLogBookCsv);

    document.querySelectorAll(".fmvc-del-user").forEach((b) => {
      b.addEventListener("click", async () => {
        if (!window.confirm(`Delete user "${b.dataset.login}"?`)) return;
        try {
          await api("/quick-action", "POST", { action: "delete_user", id: Number(b.dataset.id) });
          await loadState();
          notify(`Deleted user ${b.dataset.login}.`);
        } catch (e) {
          notify(e.message);
        }
      });
    });

    document.querySelectorAll(".fmvc-trash-post").forEach((b) => {
      b.addEventListener("click", async () => {
        try {
          await api("/quick-action", "POST", { action: "trash_post", id: Number(b.dataset.id) });
          await loadState();
          notify(`Moved post #${b.dataset.id} to Trash.`);
        } catch (e) {
          notify(e.message);
        }
      });
    });

    document.querySelectorAll(".fmvc-del-cat").forEach((b) => {
      b.addEventListener("click", async () => {
        if (!window.confirm(`Delete category "${b.dataset.name}"?`)) return;
        try {
          await api("/quick-action", "POST", { action: "delete_category", id: Number(b.dataset.id) });
          await loadState();
          notify(`Deleted category ${b.dataset.name}.`);
        } catch (e) {
          notify(e.message);
        }
      });
    });

    document.getElementById("fmvc-copy-tsv")?.addEventListener("click", () => {
      const tsv = buildSheetRows().map((r) => r.map(safeSheetCell).join("\t")).join("\n");
      navigator.clipboard.writeText(tsv).then(() => notify("Copied 13-column rows — paste directly into Google Sheets or Excel!"));
    });
  }

  async function runSingleUpdate(type, target, name, idx) {
    const resCell = document.getElementById(type === "theme" ? "fmvc-res-theme" : `fmvc-res-${idx}`);
    const verCell = document.getElementById(type === "theme" ? "fmvc-ver-theme" : `fmvc-ver-${idx}`);
    const actCell = document.getElementById(type === "theme" ? "fmvc-act-theme" : `fmvc-act-${idx}`);
    const stateCell = type === "plugin" ? document.getElementById(`fmvc-state-${idx}`) : null;
    const selEl = document.getElementById(type === "theme" ? "fmvc-theme-status" : `fmvc-plug-${idx}`);

    if (!state.beforeCrawl || !state.beforeCrawl.totals) {
      const b = await runBatchedCrawl("before", "Capturing Before baseline");
      state.beforeCrawl = b.beforeCrawl;
    }

    const startMs = Date.now();
    const timer = setInterval(() => {
      const sec = Math.max(1, Math.round((Date.now() - startMs) / 1000));
      if (resCell) resCell.innerHTML = `<span class="fmvc-spinner"></span> Updating ${esc(name)}… (${sec}s)`;
    }, 500);

    try {
      setProgress(true, `Step 1/2: Installing latest version of ${name} (preserving active state)…`, 40);
      if (resCell) resCell.innerHTML = `<span class="fmvc-spinner"></span> Installing update…`;
      const upd = await api("/update-item", "POST", { type, target });

      clearInterval(timer);

      if (!upd.updated) {
        const msg = upd.error || "Update failed.";
        if (resCell) resCell.innerHTML = `<span class="fmvc-pill fmvc-pill-red">STOP</span> <span class="fmvc-muted">${esc(msg)}</span>`;
        if (selEl) { selEl.value = "No"; applySelectTone(selEl); }
        if (type === "theme") checklist.themeStatus = "No";
        else checklist.pluginStatuses[name] = "No";
        setPluginNote(name, msg);
        await saveChecklist();
        notify(`${name}: ${msg}`);
        return false;
      }

      if (verCell) verCell.textContent = `${upd.versionAfter} (Up to date)`;
      if (actCell) actCell.innerHTML = `<span class="fmvc-pill fmvc-pill-green">Up to date</span>`;
      if (type === "plugin" && state.plugins[Number(idx)]) {
        state.plugins[Number(idx)].active = Boolean(upd.activeAfter);
        state.plugins[Number(idx)].version = upd.versionAfter;
        state.plugins[Number(idx)].updateAvailable = false;
        if (stateCell) {
          stateCell.innerHTML = renderPluginStateCell(state.plugins[Number(idx)], Number(idx));
          bindToggleHandlers();
        }
      }

      if (resCell) resCell.innerHTML = `<span class="fmvc-spinner"></span> Updated to ${esc(upd.versionAfter)} — verifying website…`;
      const ver = await runBatchedCrawl("after", `Verifying after ${name}`);
      state.beforeCrawl = ver.beforeCrawl;
      state.afterCrawl = ver.afterCrawl;
      state.compare = ver.compare;

      const box = document.getElementById("fmvc-baseline-box");
      if (box) box.innerHTML = renderBeforeAfterTable(state.beforeCrawl, state.afterCrawl, state.compare);

      const ok = Boolean(ver.compare && ver.compare.equal);
      const sheetVal = ok ? "Yes" : "No";
      if (selEl) { selEl.value = sheetVal; applySelectTone(selEl); }
      if (type === "theme") checklist.themeStatus = sheetVal;
      else checklist.pluginStatuses[name] = sheetVal;

      const activeNote = type === "plugin" ? (upd.activeAfter ? "Active" : "Deactivated") : "Active";
      const detail = ok
        ? `${upd.versionBefore} → ${upd.versionAfter} (${activeNote}) · ${ver.compare.summary}`
        : ver.compare.summary;

      setPluginNote(name, ok ? "" : detail);
      await saveChecklist();

      if (resCell) {
        resCell.innerHTML = `<span class="fmvc-pill ${ok ? "fmvc-pill-green" : "fmvc-pill-red"}">${ok ? "OK" : "STOP"}</span> <span class="fmvc-muted">${esc(detail)}</span>`;
      }
      notify(`${name}: ${detail}`);
      return ok;
    } catch (e) {
      clearInterval(timer);
      if (resCell) resCell.innerHTML = `<span class="fmvc-pill fmvc-pill-red">ERROR</span> <span class="fmvc-muted">${esc(e.message)}</span>`;
      notify(`${name} failed: ${e.message}`);
      return false;
    }
  }

  function buildSheetRows() {
    const headers = [
      "Code run as per video",
      "Updation Date",
      "Wordpress version Updation",
      "Theme Updation",
      "Plugin Name",
      "Plugin updation status",
      "User check and update",
      "Update WP email id",
      "Uncheck user creation or post",
      "Post check and take action",
      "Post category",
      "WP password change?",
      "Comments",
    ];
    const rows = [headers];
    const plugins = state.plugins.length ? state.plugins : [{ name: "(no plugins)" }];
    plugins.forEach((p, i) => {
      const status = checklist.pluginStatuses[p.name] || "Currently not for updation";
      if (i === 0) {
        rows.push([
          checklist.codeRun || "No",
          checklist.date,
          checklist.coreStatus,
          checklist.themeStatus,
          p.name,
          status,
          checklist.userCheck,
          checklist.emailUpdated,
          checklist.uncheckRegister,
          checklist.postCheck,
          checklist.categoryCheck,
          checklist.passwordChange,
          checklist.comments,
        ]);
      } else {
        rows.push(["", "", "", "", p.name, status, "", "", "", "", "", "", ""]);
      }
    });
    return rows;
  }

  function downloadCsv(rows, filename) {
    const csv = rows
      .map((r) => r.map((cell) => `"${safeSheetCell(cell).replace(/"/g, '""')}"`).join(","))
      .join("\r\n");
    const blob = new Blob([csv], { type: "text/csv;charset=utf-8;" });
    const url = URL.createObjectURL(blob);
    const a = document.createElement("a");
    a.href = url;
    a.download = filename;
    a.click();
    URL.revokeObjectURL(url);
  }

  function exportLogBookCsv() {
    const headers = [
      "Date & Time",
      "Name",
      "Timing",
      "Pages (Before)",
      "Pages (After)",
      "Sections (Before)",
      "Sections (After)",
      "Images (Before)",
      "Images (After)",
      "Hyperlinks (Before)",
      "Hyperlinks (After)",
      "Notes",
    ];
    const rows = [headers];
    for (const l of state.logbook || []) {
      const b = l.before || {};
      const a = l.after || {};
      rows.push([
        l.dateTime,
        l.name,
        l.timing,
        b.pages ?? 0,
        a.pages ?? 0,
        b.sections ?? 0,
        a.sections ?? 0,
        b.images ?? 0,
        a.images ?? 0,
        b.hyperlinks ?? 0,
        a.hyperlinks ?? 0,
        l.notes || "",
      ]);
    }
    downloadCsv(rows, `wp-maintenance-logbook-${checklist.date}.csv`);
  }

  async function loadState() {
    state = await api("/state");
    initChecklist(state);
    render();
  }

  document.getElementById("fmvc-refresh").addEventListener("click", async () => {
    if (isBusy) return;
    notify("Checking WordPress.org for latest updates…");
    try {
      state = await api("/refresh", "POST");
      initChecklist(state);
      render();
      notify("Update list refreshed.");
    } catch (e) {
      notify("Refresh failed: " + e.message);
    }
  });

  document.getElementById("fmvc-crawl-btn").addEventListener("click", async () => {
    if (isBusy) return;
    setBusy(true);
    try {
      const res = await runBatchedCrawl("before", "Capturing Before baseline");
      state.beforeCrawl = res.beforeCrawl;
      state.afterCrawl = null;
      state.compare = null;
      render();
      const t = res.beforeCrawl.totals;
      notify(`Before baseline saved: ${t.okPages} pages, ${t.sections} sections, ${t.menuLinks} menu links, ${t.hyperlinks} links, ${t.images} images, ${t.words} words, ${t.chars} chars.`);
    } catch (e) {
      notify("Crawl failed: " + e.message);
    } finally {
      setBusy(false);
      setProgress(false);
    }
  });

  document.getElementById("fmvc-run-auto").addEventListener("click", async () => {
    if (isBusy) return;
    setBusy(true);
    try {
      const b = await runBatchedCrawl("before", "Capturing Before baseline");
      state.beforeCrawl = b.beforeCrawl;
      state.afterCrawl = null;
      state.compare = null;
      const box = document.getElementById("fmvc-baseline-box");
      if (box) box.innerHTML = renderBeforeAfterTable(state.beforeCrawl, null, null);

      const list = state.plugins
        .map((p, idx) => ({ p, idx }))
        .filter(({ p }) => p.updateAvailable);

      if (!list.length) {
        notify("Before baseline captured. All plugins are already up to date.");
        return;
      }

      for (let i = 0; i < list.length; i++) {
        const { p, idx } = list[i];
        const ok = await runSingleUpdate("plugin", p.file, p.name, idx);
        if (!ok) {
          notify(`Stopped at "${p.name}". Check the Before vs After table above.`);
          return;
        }
      }

      setProgress(true, "All plugins updated & verified!", 100);
      notify(`Done! Updated ${list.length} plugin(s) 1-by-1 and all website structure checks passed.`);
    } catch (e) {
      notify("Auto-update error: " + e.message);
    } finally {
      setBusy(false);
      setProgress(false);
    }
  });

  document.getElementById("fmvc-export-csv").addEventListener("click", () => {
    downloadCsv(buildSheetRows(), `wp-maintenance-${checklist.date}.csv`);
  });

  loadState().catch((e) => {
    app.setAttribute("aria-busy", "false");
    app.textContent = "Failed to load checklist: " + e.message;
  });
})();

/**
 * Variety page (tabs + filters + list/grid view) - universal for all papers
 *
 * It automatically detects the current "paper" from URL path:
 *   /static/<paper>/variety.html  -> paper = <paper>
 * and loads JSON from:
 *   /static/<paper>/varieties.json
 *
 * Supported fallback:
 *   - query param ?paper=tomato
 *   - default paper = "tomato"
 */
(function () {
  function detectPaper() {
    const path = (window.location && window.location.pathname) ? window.location.pathname : "";
    const m = path.match(/\/static\/([^\/]+)\//);
    if (m && m[1]) return m[1];

    const sp = new URLSearchParams(window.location.search || "");
    const qp = sp.get("paper");
    if (qp) return qp;

    return "tomato";
  }

  const paper = detectPaper();
  const isNegi = paper === "negi";
  const DATA_URL = `/static/${paper}/varieties.json`;
  const DEFAULT_SEASON = "summer-autumn";
  const LEGACY_SEASON_LABELS = {
    "winter-spring": "冬春",
    "summer-autumn": "夏秋",
  };
  let seasonDefinitions = null;
  let seasonByKey = new Map();
  let seasonsLoaded = false;

  const TAB_KEYS = ["all", "large", "midi", "mini", "rootstock"];
  const CATEGORY_LABELS = {
    all: "全品種検索",
    large: "大玉トマト",
    midi: "ミディトマト",
    mini: "ミニトマト",
    rootstock: "台木用トマト",
  };

  const DISEASE_FILTER_OPTIONS = [
    { key: "", label: "指定なし" },
    { key: "青枯病", label: "青枯病" },
    { key: "褐色根腐病", label: "褐色根腐病" },
    { key: "萎凋病", label: "萎凋病" },
    { key: "半身萎凋病", label: "半身萎凋病" },
    { key: "ToMV", label: "ToMV（モザイクウイルス）" },
    { key: "黄化葉巻病", label: "黄化葉巻病（TYLCV）" },
    { key: "葉かび病", label: "葉かび病" },
    { key: "ネコブセンチュウ", label: "ネコブセンチュウ" },
  ];

  let displayMode = "master";
  let displayImages = {};
  let allVarieties = [];
  let pointCardsBySeason = {};
  let varietyHeadingsBySeason = {};
  let expertIntroBySeason = {};
  let currentTab = "all";
  let currentView = "list";
  let currentSeason = getInitialSeason();

  const el = {
    tabButtons: Array.from(document.querySelectorAll(".tab-button")),
    seasonButtons: Array.from(document.querySelectorAll("#seasonSelector .selector-btn")),
    seasonPanels: Array.from(document.querySelectorAll("[data-season-panel]")),
    searchInput: document.getElementById("searchInput"),
    categoryFilter: document.getElementById("categoryFilter"),
    companyFilter: document.getElementById("companyFilter"),
    diseaseFilter: document.getElementById("diseaseFilter"),
    clearBtn: document.getElementById("clearFilters"),
    pills: document.getElementById("activePills"),
    filterToggle: document.getElementById("filterToggle"),
    filterRow: document.getElementById("filterRow"),
    gridBtn: document.getElementById("gridViewBtn"),
    listBtn: document.getElementById("listViewBtn"),
    resultsCount: document.getElementById("resultsCount"),
    grid: document.getElementById("varietyGrid"),
    gridInner: document.getElementById("varietyGridInner"),
    emptyState: document.getElementById("emptyState"),
    tableLegend: document.getElementById("tableLegend"),
    pointCards: Array.from(document.querySelectorAll(".points-grid .point-card")),
    articleTitle: document.querySelector(".article-title"),
    articleSubtitle: document.querySelector(".article-subtitle"),
    expertIntro: document.querySelector(".expert-intro"),
  };

  function normalize(s) {
    return (s ?? "").toString().trim().toLowerCase();
  }

  function escapeHtml(s) {
    return (s ?? "")
      .toString()
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;")
      .replace(/'/g, "&#039;");
  }

  function uniqueSorted(arr) {
    return Array.from(new Set(arr.filter(Boolean))).sort((a, b) => a.localeCompare(b, "ja"));
  }

  function normalizeSeasonValue(value) {
    const raw = (value ?? "").toString().trim();
    if (!raw) return "";
    // Exact content key or actual term slug; never guess from a different paper.
    if (seasonDefinitions !== null) {
      if (seasonByKey.has(raw)) return raw;
      const slugMatch = seasonDefinitions.find(item => item.slug === raw);
      if (slugMatch) return slugMatch.key;
    }
    const s = normalize(raw).replace(/[_\s]+/g, "-");
    let key = "";
    if (["冬春", "winter", "winterspring", "winter-spring"].includes(s)) key = "winter-spring";
    if (["夏秋", "summer", "summerautumn", "summer-autumn"].includes(s)) key = "summer-autumn";
    return seasonDefinitions === null || seasonByKey.has(key) ? key : "";
  }

  function getSeasonLabel(value) {
    const key = normalizeSeasonValue(value);
    return seasonByKey.get(key)?.name || LEGACY_SEASON_LABELS[key] || "";
  }

  // JSON is authoritative, including an intentionally empty SEASON list.
  function configureSeasonButtons(json) {
    if (!json || !Array.isArray(json.seasons)) return;
    const seen = new Set();
    seasonDefinitions = json.seasons.filter(item => {
      if (!item || typeof item.key !== "string" || !item.key || typeof item.name !== "string"
          || !Number.isInteger(Number(item.id)) || Number(item.id) < 0 || seen.has(item.key)) return false;
      seen.add(item.key);
      return true;
    });
    seasonByKey = new Map(seasonDefinitions.map(item => [item.key, item]));
    if (!seasonByKey.has(currentSeason)) currentSeason = seasonDefinitions[0]?.key || "";
    const root = document.getElementById("seasonSelector");
    if (!root) return;
    const buttons = seasonDefinitions.map(item => {
      const btn = document.createElement("button");
      btn.type = "button";
      btn.className = "selector-btn";
      btn.dataset.season = item.key;
      btn.dataset.seasonId = String(item.id);
      btn.textContent = item.name;
      btn.addEventListener("click", () => applySeason(item.key));
      return btn;
    });
    root.replaceChildren(...buttons);
    el.seasonButtons = buttons;
    const group = root.closest(".variety-season-selector");
    if (group) group.hidden = buttons.length === 0;
  }

  function getInitialSeason() {
    const active = document.querySelector("#seasonSelector .selector-btn.active");
    if (active && active.dataset && active.dataset.season) {
      return normalizeSeasonValue(active.dataset.season);
    }

    const first = document.querySelector("#seasonSelector .selector-btn");
    if (first && first.dataset && first.dataset.season) {
      return normalizeSeasonValue(first.dataset.season);
    }

    return DEFAULT_SEASON;
  }

  function syncSeasonButtons() {
    el.seasonButtons.forEach((btn) => {
      const btnSeason = normalizeSeasonValue(btn.dataset.season || "");
      const label = getSeasonLabel(btnSeason);
      if (label) btn.textContent = label;
      const active = btnSeason === currentSeason;
      btn.classList.toggle("active", active);
      btn.setAttribute("aria-pressed", active ? "true" : "false");
    });
  }

  function syncSeasonPanels() {
    if (document.body) {
      document.body.setAttribute("data-variety-season", currentSeason);
      document.body.setAttribute("data-variety-season-id", String(seasonByKey.get(currentSeason)?.id || ""));
      if (seasonsLoaded) document.body.setAttribute("data-variety-season-ready", "1");
    }

    el.seasonPanels.forEach((panel) => {
      const panelSeason = normalizeSeasonValue(panel.getAttribute("data-season-panel") || "");
      const active = !!currentSeason && panelSeason === currentSeason;
      panel.hidden = !active;
    });
  }



  function textToParagraphsHtml(text) {
    const normalized = (text ?? "").toString().replace(/\r\n/g, "\n").replace(/\r/g, "\n");
    const parts = normalized.split(/\n{2,}/).map((s) => s.trim()).filter(Boolean);
    if (!parts.length) {
      const single = normalized.trim();
      return single ? `<p>${escapeHtml(single).replace(/\n/g, "<br>")}</p>` : "";
    }
    return parts.map((part) => `<p>${escapeHtml(part).replace(/\n/g, "<br>")}</p>`).join("");
  }


  function getVarietyHeadingForSeason(seasonValue) {
    const seasonKey = normalizeSeasonValue(seasonValue);
    const map = (varietyHeadingsBySeason && typeof varietyHeadingsBySeason === "object") ? varietyHeadingsBySeason : {};
    return map[seasonKey] || (seasonDefinitions === null ? map[DEFAULT_SEASON] : null) || {};
  }

  function renderVarietyHeading() {
    const heading = getVarietyHeadingForSeason(currentSeason);
    const title = typeof heading.title === "string" ? heading.title.trim() : "";
    const subtitle = typeof heading.subtitle === "string" ? heading.subtitle.trim() : "";

    if (el.articleTitle) {
      if (title !== "") el.articleTitle.innerHTML = title;
      else if (seasonsLoaded && seasonDefinitions !== null) el.articleTitle.textContent = isNegi ? "ネギの品種情報" : "品種情報";
    }

    if (el.articleSubtitle && (subtitle !== "" || (seasonsLoaded && seasonDefinitions !== null))) {
      el.articleSubtitle.textContent = subtitle;
    }
  }

  function getExpertIntroForSeason(seasonValue) {
    const seasonKey = normalizeSeasonValue(seasonValue);
    const map = (expertIntroBySeason && typeof expertIntroBySeason === "object") ? expertIntroBySeason : {};
    return map[seasonKey] || (seasonDefinitions === null ? map[DEFAULT_SEASON] : null) || {};
  }

  function renderExpertIntro() {
    if (!el.expertIntro) return;
    const intro = getExpertIntroForSeason(currentSeason);
    const body = typeof intro.text === "string" ? intro.text.trim() : "";
    el.expertIntro.innerHTML = body !== "" ? textToParagraphsHtml(body) : "";
    const section = el.expertIntro.closest("[data-variety-hide-when-empty]");
    if (section) section.hidden = body === "";
  }

  function getPointCardsForSeason(seasonValue) {
    const seasonKey = normalizeSeasonValue(seasonValue);
    const map = (pointCardsBySeason && typeof pointCardsBySeason === "object") ? pointCardsBySeason : {};
    return map[seasonKey] || (seasonDefinitions === null ? map[DEFAULT_SEASON] : null) || {};
  }

  function renderPointCards() {
    if (!el.pointCards || !el.pointCards.length) return;
    const cards = getPointCardsForSeason(currentSeason);
    const grid = document.querySelector('.points-grid');
    let visibleCount = 0;

    el.pointCards.forEach((card, idx) => {
      const data = cards[String(idx + 1)] || cards[idx + 1] || {};
      const titleEl = card.querySelector('.point-title');
      const textEl = card.querySelector('.point-text');
      const title = typeof data.title === 'string' ? data.title.trim() : '';
      const body = typeof data.text === 'string' ? data.text.trim() : '';
      const hasContent = title !== '' || body !== '';

      if (titleEl) titleEl.textContent = title;

      if (textEl) {
        if (body !== '') {
          textEl.innerHTML = textToParagraphsHtml(body);
        } else {
          textEl.innerHTML = '';
        }
      }

      card.hidden = !hasContent;
      card.style.display = hasContent ? '' : 'none';

      if (hasContent) {
        visibleCount += 1;
      }
    });

    if (grid) {
      grid.dataset.visibleCards = String(visibleCount);
      grid.classList.toggle('points-grid-two-columns', visibleCount === 2);
      grid.classList.toggle('points-grid-one-column', visibleCount === 1);
      const section = grid.closest("[data-variety-hide-when-empty]");
      if (section) section.hidden = visibleCount === 0;
    }
  }

  function applySeason(seasonValue) {
    currentSeason = normalizeSeasonValue(seasonValue);
    syncSeasonButtons();
    syncSeasonPanels();
    renderVarietyHeading();
    renderExpertIntro();
    renderPointCards();
    refreshCompanyOptions();
    render();
    if (seasonsLoaded) {
      document.dispatchEvent(new CustomEvent("variety-season-changed", {
        detail: { key: currentSeason, id: Number(seasonByKey.get(currentSeason)?.id || 0) }
      }));
    }
  }

  function setActiveTab(tabKey, options = {}) {
    const syncCategorySelect = options.syncCategorySelect !== false;
    currentTab = TAB_KEYS.includes(tabKey) ? tabKey : "all";

    el.tabButtons.forEach((btn) => {
      const active = btn.dataset.tab === currentTab;
      btn.classList.toggle("active", active);
      btn.setAttribute("aria-selected", active ? "true" : "false");
    });

    if (syncCategorySelect && el.categoryFilter) {
      el.categoryFilter.value = currentTab === "all" ? "" : currentTab;
    }

    render();
  }

  function setView(viewKey) {
    currentView = (viewKey === "grid" || viewKey === "list") ? viewKey : "list";

    if (el.gridBtn) el.gridBtn.classList.toggle("active", currentView === "grid");
    if (el.listBtn) el.listBtn.classList.toggle("active", currentView === "list");

    if (el.grid) {
      el.grid.classList.toggle("list-view", currentView === "list");
      el.grid.classList.toggle("grid-view", currentView === "grid");
      el.grid.style.display = "";
    }

    if (el.tableLegend) el.tableLegend.style.display = currentView === "list" ? "" : "none";

    render();
  }

  function getRes(v, keys) {
    const res = (v && typeof v.res === "object" && v.res) ? v.res : {};
    for (const k of keys) {
      if (res[k] != null && res[k] !== "") return res[k];
    }
    return "";
  }

  function isResPresent(symbol) {
    const s = (symbol ?? "").toString().trim();
    return !!(s && s !== "-" && s !== "—");
  }

  function cellSymbol(symbol) {
    const s = (symbol ?? "").toString().trim();
    if (!s || s === "-" || s === "—") return `<span class="cell-empty">-</span>`;
    if (s === "◎" || s === "○") return `<span class="cell-high">${escapeHtml(s)}</span>`;
    if (s === "△") return `<span class="cell-medium">${escapeHtml(s)}</span>`;
    if (s === "●") return `<span class="cell-filled">${escapeHtml(s)}</span>`;
    return `<span>${escapeHtml(s)}</span>`;
  }

  function createNameCell(v) {
    const hasImg = !!(v && v.image);
    const url = (v && v.link) ? String(v.link).trim() : "";

    const bg = hasImg
      ? (url
          ? `<a href="${escapeHtml(url)}" target="_blank" rel="noopener" aria-label="${escapeHtml((v.name || "") + " の詳細へ")}" style="position:absolute; inset:0; z-index:1; display:block;">
               <img class="name-cell-bg" src="${escapeHtml(v.image)}" alt="${escapeHtml(v.name)}" onerror="this.style.display='none'">
             </a>`
          : `<img class="name-cell-bg" src="${escapeHtml(v.image)}" alt="${escapeHtml(v.name)}" onerror="this.style.display='none'">`)
      : "";
    const nameHtml = url
      ? `<a href="${escapeHtml(url)}" target="_blank" rel="noopener" class="variety-name-link">${escapeHtml(v.name)}</a>`
      : `${escapeHtml(v.name)}`;

    return `
      <td class="name-cell" rowspan="2">
        ${bg}
        <div class="name-cell-inner"><span>${nameHtml}</span></div>
      </td>
    `;
  }

  function buildTableForCategory(categoryKey, varieties) {
    const headerClass =
      categoryKey === "midi" ? "midi" :
      categoryKey === "mini" ? "mini" :
      categoryKey === "rootstock" ? "rootstock" : "large";

    const label = CATEGORY_LABELS[categoryKey] || categoryKey;
    const count = varieties.length;

    const thead = `
      <thead>
        <tr>
          <th class="name-col" rowspan="2">品種名</th>
          <th colspan="4">※1 高温期の</th>
          <th rowspan="2">黄化葉巻病<br>※2</th>
          <th rowspan="2">葉かび病<br>※3</th>
          <th rowspan="2">根腐<br>萎凋病<br>※4</th>
          <th colspan="2">萎ちょう病 ※4</th>
          <th rowspan="2">斑点病<br>※4</th>
          <th rowspan="2">半身<br>萎ちょう病<br>※4</th>
          <th rowspan="2">ネコブ<br>センチュウ</th>
          <th rowspan="2">ToMV</th>
        </tr>
        <tr>
          <th>果実<br>肥大性</th>
          <th>着果性</th>
          <th>耐裂<br>果性</th>
          <th>耐尻<br>腐れ</th>
          <th>R1</th>
          <th>R2</th>
        </tr>
      </thead>
    `;

    const rows = varieties.map((v) => {
      const r = (k, fallback) => {
        const val = getRes(v, [k]);
        if (val) return val;
        return fallback || "";
      };

      const tomv = (getRes(v, ["tomvType", "ToMV"]) || "").toString().trim();
      const url = (v && v.link) ? String(v.link).trim() : "";
      const rowClass = url ? "clickable-row" : "";
      const rowAttrs = url
        ? `data-link="${escapeHtml(url)}" role="link" tabindex="0" aria-label="${escapeHtml((v.name || "") + " の詳細へ")}" `
        : "";

      return `
        <tr class="variety-row-top ${rowClass}" ${rowAttrs}>
          ${createNameCell(v)}
          <td>${cellSymbol(r("果実肥大性", "○"))}</td>
          <td>${cellSymbol(r("着果性", "○"))}</td>
          <td>${cellSymbol(r("耐裂果性", "○"))}</td>
          <td>${cellSymbol(r("耐尻腐れ", "○"))}</td>
          <td>${cellSymbol(r("黄化葉巻病", ""))}</td>
          <td>${cellSymbol(r("葉かび病", ""))}</td>
          <td>${cellSymbol(r("根腐萎凋病", ""))}</td>
          <td>${cellSymbol(r("萎凋病R1", "○"))}</td>
          <td>${cellSymbol(r("萎凋病R2", "○"))}</td>
          <td>${cellSymbol(r("斑点病", ""))}</td>
          <td>${cellSymbol(r("半身萎凋病", ""))}</td>
          <td>${cellSymbol(r("ネコブセンチュウ", ""))}</td>
          <td class="cell-tomv">${escapeHtml(tomv || "-")}</td>
        </tr>
        <tr class="variety-row-bottom ${rowClass}" ${rowAttrs}>
          <td class="cell-features" colspan="12">${escapeHtml(v.description || "")}</td>
          <td class="cell-company">${escapeHtml(v.company || "")}</td>
        </tr>
      `;
    }).join("");

    return `
      <section class="category-section">
        <div class="category-header ${headerClass}">
          <span>${escapeHtml(label)}</span>
          <span class="category-count">${escapeHtml(String(count))}品種</span>
        </div>
        <div class="variety-table-wrapper">
          <table class="variety-table variety-table-2row">
            ${thead}
            <tbody>${rows}</tbody>
          </table>
        </div>
      </section>
    `;
  }

  function renderGridCard(v) {
    const img = v.image ? `<img src="${escapeHtml(v.image)}" alt="${escapeHtml(v.name)}">` : "";
    const categoryKey = (v.category || "").toString().trim();
    const categoryLabel = isNegi ? categoryKey : CATEGORY_LABELS[categoryKey] || categoryKey;
    const categoryClass = categoryKey ? ` ${escapeHtml(categoryKey)}` : "";

    const traits = [
      { key: "果実肥大性", label: "果実肥大性" },
      { key: "着果性", label: "着果性" },
      { key: "耐裂果性", label: "耐裂果性" },
      { key: "耐尻腐れ", label: "耐尻腐れ" },
    ];

    function traitClass(symbol) {
      const s = (symbol || "").toString().trim();
      if (s === "◎" || s === "○" || s === "●") return "is-good";
      if (s === "△") return "is-medium";
      return "is-none";
    }

    const traitPills = isNegi ? "" : traits.map((t) => {
      const sym = getRes(v, [t.key]) || "";
      const cls = traitClass(sym);
      const symLabel = sym ? `<span class="trait-symbol">${escapeHtml(sym)}</span>` : "";
      return `
        <span class="trait-pill ${cls}">
          <span class="trait-dot" aria-hidden="true"></span>
          <span class="trait-label">${escapeHtml(t.label)}</span>
          ${symLabel}
        </span>
      `.trim();
    }).join("");

    const tomv = (getRes(v, ["tomvType", "ToMV"]) || "").toString().trim();
    const tomvBadge = !isNegi && tomv ? `<span class="resistance-badge">ToMV ${escapeHtml(tomv)}</span>` : "";
    const seasonLabel = getSeasonLabel(v.season_slug || v.season || currentSeason);
    const seasonBadge = seasonLabel ? `<span class="resistance-badge">${escapeHtml(seasonLabel)}</span>` : "";

    return `
      <div class="variety-card ${v.image ? "" : "no-image"}" tabindex="0">
        <div class="card-image-hero">
          ${img}
          ${categoryLabel ? `<div class="card-category${categoryClass}">${escapeHtml(categoryLabel)}</div>` : ""}
        </div>

        <div class="card-header">
          <h3 class="card-title">${escapeHtml(v.name)}</h3>
          <div class="card-company"><span class="company-icon" aria-hidden="true"></span>${escapeHtml(v.company || "")}</div>
        </div>

        <div class="card-summary">
          <div class="trait-pills">${traitPills}</div>
          ${(tomvBadge || seasonBadge) ? `<div class="resistance-row">${seasonBadge}${tomvBadge}</div>` : ""}
          <p class="card-description">${escapeHtml(v.description || "")}</p>
        </div>
      </div>
    `;
  }

  function getFilters() {
    const keyword = normalize(el.searchInput?.value);
    const category = el.categoryFilter?.value || "";
    const company = el.companyFilter?.value || "";
    const disease = el.diseaseFilter?.value || "";
    const tabConstraint = currentTab !== "all" ? currentTab : "";
    return { keyword, category, company, disease, tabConstraint };
  }

  function matchKeyword(v, keyword) {
    if (!keyword) return true;

    const base = [
      v.name,
      v.company,
      v.description,
      v.category,
      (isNegi ? v.category : CATEGORY_LABELS[v.category]) || "",
      getSeasonLabel(v.season_slug || v.season || ""),
    ].join(" ").toLowerCase();

    if (base.includes(keyword)) return true;

    const res = (v && typeof v.res === "object" && v.res) ? v.res : {};
    for (const [k, val] of Object.entries(res)) {
      const s = `${k} ${val}`.toLowerCase();
      if (s.includes(keyword)) return true;
    }
    return false;
  }

  function getVarietiesForCurrentSeason() {
    if (!currentSeason) return [];
    return allVarieties.filter((v) => normalizeSeasonValue(v.season_slug || v.season || "") === currentSeason);
  }

  function getFilteredList() {
    const { keyword, category, company, disease, tabConstraint } = getFilters();

    return getVarietiesForCurrentSeason().filter((v) => {
      const cat = v.category || "";
      if (tabConstraint && cat !== tabConstraint) return false;
      if (category && cat !== category) return false;
      if (company && (v.company || "") !== company) return false;

      if (disease) {
        if (disease === "ToMV") {
          const tomv = (getRes(v, ["tomvType", "ToMV"]) || "").toString().trim();
          if (!tomv || tomv === "-" || tomv === "—") return false;
        } else if (disease === "萎凋病") {
          const r1 = getRes(v, ["萎凋病R1"]);
          const r2 = getRes(v, ["萎凋病R2"]);
          if (!isResPresent(r1) && !isResPresent(r2)) return false;
        } else {
          const sym = getRes(v, [disease]);
          if (!isResPresent(sym)) return false;
        }
      }

      return matchKeyword(v, keyword);
    });
  }

  function renderPills() {
    if (!el.pills) return;
    const { keyword, category, company, disease } = getFilters();
    const pills = [];

    if (category) {
      pills.push({
        key: "category",
        label: `カテゴリ: ${isNegi ? category : CATEGORY_LABELS[category] || category}`,
        onRemove: () => {
          if (el.categoryFilter) el.categoryFilter.value = "";
          setActiveTab("all");
        },
      });
    } else if (currentTab !== "all") {
      pills.push({
        key: "tab",
        label: `カテゴリ: ${CATEGORY_LABELS[currentTab]}`,
        onRemove: () => setActiveTab("all"),
      });
    }

    if (company) {
      pills.push({
        key: "company",
        label: `メーカー: ${company}`,
        onRemove: () => { if (el.companyFilter) el.companyFilter.value = ""; render(); },
      });
    }

    if (disease) {
      const opt = DISEASE_FILTER_OPTIONS.find((o) => o.key === disease);
      pills.push({
        key: "disease",
        label: `病害: ${(opt && opt.label) ? opt.label : disease}`,
        onRemove: () => { if (el.diseaseFilter) el.diseaseFilter.value = ""; render(); },
      });
    }

    if (keyword) {
      pills.push({
        key: "keyword",
        label: `検索: ${keyword}`,
        onRemove: () => { if (el.searchInput) el.searchInput.value = ""; render(); },
      });
    }

    if (pills.length === 0) {
      el.pills.innerHTML = "";
      return;
    }

    el.pills.innerHTML = pills.map((p) => `
      <span class="pill" data-pill="${escapeHtml(p.key)}">
        ${escapeHtml(p.label)}
        <span class="pill-remove" role="button" tabindex="0" aria-label="削除">×</span>
      </span>
    `).join("");

    Array.from(el.pills.querySelectorAll(".pill")).forEach((pillEl, idx) => {
      const btn = pillEl.querySelector(".pill-remove");
      const pill = pills[idx];
      if (!btn || !pill) return;

      const act = () => pill.onRemove();
      btn.addEventListener("click", act);
      btn.addEventListener("keydown", (e) => {
        if (e.key === "Enter" || e.key === " ") {
          e.preventDefault();
          act();
        }
      });
    });
  }

  function bindClickableVarietyRows(root) {
    if (!root) return;

    const tables = root.querySelectorAll(".variety-table");
    tables.forEach((table) => {
      if (table.dataset && table.dataset.rowClickBound === "1") return;
      if (table.dataset) table.dataset.rowClickBound = "1";

      table.addEventListener("click", function (e) {
        const target = e.target;
        if (!target || !target.closest) return;

        const a = target.closest("a");
        if (a) return;

        const tr = target.closest("tr.clickable-row");
        if (!tr || !table.contains(tr)) return;

        const link = tr.getAttribute("data-link");
        if (!link) return;
        window.open(link, "_blank", "noopener");
      });

      table.addEventListener("keydown", function (e) {
        const key = e.key;
        if (key !== "Enter" && key !== " ") return;

        const target = e.target;
        if (!target || !target.closest) return;

        const tr = target.closest("tr.clickable-row");
        if (!tr || !table.contains(tr)) return;

        const link = tr.getAttribute("data-link");
        if (!link) return;

        e.preventDefault();
        window.open(link, "_blank", "noopener");
      });
    });
  }

  function renderDisplayMode() {
    const showMaster = displayMode !== "image";
    document.querySelectorAll("[data-variety-master-section]").forEach(section => {
      section.hidden = !showMaster;
    });
    const section = document.querySelector("[data-variety-display-image]");
    const link = document.querySelector("[data-variety-display-image-link]");
    if (!section || !link) return;
    // Clear the previous season immediately, including when no image is registered.
    section.hidden = true;
    link.removeAttribute("href");
    link.replaceChildren();
    if (showMaster || !currentSeason) return;
    const data = Object.prototype.hasOwnProperty.call(displayImages, currentSeason)
      ? displayImages[currentSeason] : null;
    if (!data || typeof data.url !== "string" || !data.url.startsWith("/static/wp-content/uploads/")) return;
    // Only serve same-origin media paths from the static uploads directory.
    let url;
    try {
      url = new URL(data.url, window.location.origin);
      if (url.origin !== window.location.origin || !url.pathname.startsWith("/static/wp-content/uploads/")) return;
    } catch (_) { return; }
    const img = document.createElement("img");
    img.alt = typeof data.alt === "string" && data.alt.trim() ? data.alt : `${getSeasonLabel(currentSeason)}の品種一覧`;
    img.addEventListener("error", () => {
      // A previous image's late error must not hide a newly selected SEASON.
      if (link.firstElementChild === img) {
        section.hidden = true;
        link.removeAttribute("href");
        link.replaceChildren();
      }
    });
    link.href = url.href;
    link.appendChild(img);
    section.hidden = false;
    img.src = url.href;
  }

  function render() {
    // During initialization wait for JSON so an image-only paper never flashes the filters.
    if (!seasonsLoaded) return;
    renderDisplayMode();
    if (displayMode === "image") return;
    const list = getFilteredList();
    renderPills();

    if (el.resultsCount) {
      el.resultsCount.innerHTML = `検索結果: <strong>${escapeHtml(String(list.length))}</strong> 品種`;
    }

    const isEmpty = list.length === 0;
    if (el.emptyState) el.emptyState.style.display = isEmpty ? "" : "none";
    if (!el.gridInner) return;

    if (isEmpty) {
      el.gridInner.innerHTML = "";
      return;
    }

    if (currentView === "grid") {
      el.gridInner.innerHTML = list.map(renderGridCard).join("");
      return;
    }

    if (isNegi) {
      const rows = list.map((v) => {
        const link = /^https?:\/\//i.test(v.link.trim()) ? v.link.trim() : "";
        const name = escapeHtml(v.name);
        return `<tr>
          <th scope="row">${link ? `<a href="${escapeHtml(link)}" target="_blank" rel="noopener">${name}</a>` : name}</th>
          <td>${escapeHtml(v.company)}</td>
          <td>${escapeHtml(v.description)}</td>
        </tr>`;
      });
      el.gridInner.innerHTML = `<div class="variety-table-wrapper"><table class="variety-table">
        <thead><tr><th>品種名</th><th>種苗会社</th><th>特性</th></tr></thead>
        <tbody>${rows.join("")}</tbody>
      </table></div>`;
      return;
    }

    const grouped = {
      large: [],
      midi: [],
      mini: [],
      rootstock: [],
    };
    list.forEach((v) => {
      const c = v.category || "large";
      if (!grouped[c]) grouped[c] = [];
      grouped[c].push(v);
    });

    const sections = ["large", "midi", "mini", "rootstock"]
      .filter((k) => grouped[k] && grouped[k].length > 0)
      .map((k) => buildTableForCategory(k, grouped[k]))
      .join("");

    el.gridInner.innerHTML = sections || "";
    bindClickableVarietyRows(el.gridInner);
  }

  function populateSelectOptions() {
    if (el.categoryFilter) {
      const categories = isNegi ? uniqueSorted(allVarieties.map((v) => v.category)) : ["large", "midi", "mini", "rootstock"];
      el.categoryFilter.innerHTML =
        `<option value="">すべて</option>` +
        categories
          .map((k) => `<option value="${escapeHtml(k)}">${escapeHtml(isNegi ? k : CATEGORY_LABELS[k] || k)}</option>`)
          .join("");
    }

    if (el.diseaseFilter) {
      el.diseaseFilter.innerHTML = DISEASE_FILTER_OPTIONS
        .map((o) => `<option value="${escapeHtml(o.key)}">${escapeHtml(o.label)}</option>`)
        .join("");
    }

    refreshCompanyOptions();
  }

  function refreshCompanyOptions() {
    if (!el.companyFilter) return;

    const currentValue = el.companyFilter.value || "";
    const companies = uniqueSorted(getVarietiesForCurrentSeason().map((v) => v.company));
    el.companyFilter.innerHTML =
      `<option value="">すべて</option>` +
      companies.map((c) => `<option value="${escapeHtml(c)}">${escapeHtml(c)}</option>`).join("");

    if (currentValue && companies.includes(currentValue)) {
      el.companyFilter.value = currentValue;
    } else {
      el.companyFilter.value = "";
    }
  }

  async function loadData() {
    const res = await fetch(DATA_URL, { cache: "no-store" });
    if (!res.ok) throw new Error(`Failed to load ${DATA_URL}: ${res.status}`);
    const json = await res.json();

    configureSeasonButtons(json);
    displayMode = json?.display?.mode === "image" ? "image" : "master";
    displayImages = json?.display?.images && typeof json.display.images === "object" && !Array.isArray(json.display.images)
      ? json.display.images : {};
    const items = Array.isArray(json) ? json : (json?.items ?? []);
    pointCardsBySeason = (!Array.isArray(json) && json && typeof json.point_cards === 'object' && json.point_cards) ? json.point_cards : {};
    varietyHeadingsBySeason = (!Array.isArray(json) && json && typeof json.variety_headings === 'object' && json.variety_headings)
      ? json.variety_headings
      : Object.fromEntries(Object.entries(pointCardsBySeason).map(([seasonKey, seasonData]) => [seasonKey, (seasonData && typeof seasonData === 'object' && seasonData._heading && typeof seasonData._heading === 'object') ? seasonData._heading : {}]));
    expertIntroBySeason = (!Array.isArray(json) && json && typeof json.expert_intro === 'object' && json.expert_intro)
      ? json.expert_intro
      : Object.fromEntries(Object.entries(pointCardsBySeason).map(([seasonKey, seasonData]) => [seasonKey, (seasonData && typeof seasonData === 'object' && seasonData._expert_intro && typeof seasonData._expert_intro === 'object') ? seasonData._expert_intro : {}]));
    allVarieties = (items || []).map((v) => ({
      id: v.id,
      link: v.link ?? "",
      name: v.name ?? "",
      category: isNegi ? (CATEGORY_LABELS[v.category] ? "" : v.category ?? "") : v.category ?? "large",
      company: v.company ?? "",
      season: v.season ?? "",
      season_slug: normalizeSeasonValue(v.season_slug || v.season || ""),
      description: v.description ?? v.features ?? "",
      image: v.image ?? "",
      res: (v && typeof v.res === "object" && v.res) ? v.res : {},
    }));

    populateSelectOptions();
    seasonsLoaded = true;
    applySeason(currentSeason);
  }

  function bindEvents() {
    el.tabButtons.forEach((btn) => {
      btn.addEventListener("click", () => setActiveTab(btn.dataset.tab));
    });

    el.seasonButtons.forEach((btn) => {
      btn.addEventListener("click", () => applySeason(btn.dataset.season || DEFAULT_SEASON));
    });

    const onChange = () => {
      const selectedCategory = el.categoryFilter?.value || "";
      if (selectedCategory) {
        setActiveTab(selectedCategory, { syncCategorySelect: false });
      } else {
        setActiveTab("all", { syncCategorySelect: false });
      }
      render();
    };

    el.searchInput?.addEventListener("input", render);
    el.categoryFilter?.addEventListener("change", onChange);
    el.companyFilter?.addEventListener("change", render);
    el.diseaseFilter?.addEventListener("change", render);

    el.clearBtn?.addEventListener("click", () => {
      if (el.searchInput) el.searchInput.value = "";
      if (el.categoryFilter) el.categoryFilter.value = "";
      if (el.companyFilter) el.companyFilter.value = "";
      if (el.diseaseFilter) el.diseaseFilter.value = "";
      setActiveTab("all");
      render();
    });

    el.gridBtn?.addEventListener("click", () => setView("grid"));
    el.listBtn?.addEventListener("click", () => setView("list"));

    el.filterToggle?.addEventListener("click", () => {
      if (!el.filterRow) return;
      const isOpen = el.filterRow.classList.toggle("active");
      el.filterToggle?.classList.toggle("active", isOpen);
      el.filterToggle?.setAttribute("aria-expanded", isOpen ? "true" : "false");
    });
  }

  function bindPointCardAccordion() {
    const cards = Array.from(document.querySelectorAll('.point-card'));
    if (!cards.length) return;

    cards.forEach((card) => {
      const title = card.querySelector('.point-title');
      if (!title) return;
      if (title.dataset && title.dataset.accBound === '1') return;
      if (title.dataset) title.dataset.accBound = '1';

      title.addEventListener('click', function (e) {
        if (window.innerWidth < 768) {
          e.preventDefault();
          card.classList.toggle('open');
        }
      });
    });
  }

  bindEvents();
  bindPointCardAccordion();
  syncSeasonButtons();
  syncSeasonPanels();
  setView("list");
  loadData().catch((err) => {
    console.error(err);
    displayMode = "master";
    renderDisplayMode();
    const msg =
      `<div class="loading">データの読み込みに失敗しました。<br>` +
      `URL: ${escapeHtml(DATA_URL)}<br>` +
      `console を確認してください。</div>`;

    if (el.grid) el.grid.innerHTML = msg;
  });
})();

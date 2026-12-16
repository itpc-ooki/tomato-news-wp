(() => {
  "use strict";

  const grid = document.querySelector("[data-negi-advertisements]");
  if (!grid) return;
  const status = document.querySelector("[data-negi-advertisements-status]");
  const isPreview = grid.dataset.negiAdvertisements === "preview";

  function element(tag, className, text) {
    const el = document.createElement(tag);
    if (className) el.className = className;
    if (text != null) el.textContent = String(text);
    return el;
  }

  function imageUrl(value) {
    if (typeof value !== "string" || !value.trim()) return "";
    try {
      const url = new URL(value, window.location.href);
      return ["http:", "https:"].includes(url.protocol) ? url.href : "";
    } catch (_) {
      return "";
    }
  }

  function makeCard(item) {
    const card = element("a", "negi-advertisement-card");
    card.href = "./detail.html?id=" + encodeURIComponent(String(item.id));
    const media = element("div", "negi-advertisement-media");
    const placeholder = () => media.replaceChildren(element("span", "negi-advertisement-placeholder", "画像準備中"));
    const src = imageUrl(item.featured_image);
    if (src) {
      const img = element("img");
      img.src = src;
      img.alt = String(item.title || "");
      img.loading = "lazy";
      img.addEventListener("error", placeholder, { once: true });
      media.appendChild(img);
    } else {
      placeholder();
    }
    const caption = element("div", "negi-advertisement-caption");
    const meta = element("p", "negi-advertisement-meta");
    meta.appendChild(element("span", "negi-advertisement-label", "ねぎ特集"));
    if (/^\d{4}-\d{2}-\d{2}$/.test(String(item.date || ""))) {
      const time = element("time", "", String(item.date).replace(/-/g, "/"));
      time.dateTime = String(item.date);
      meta.appendChild(time);
    }
    caption.appendChild(meta);
    caption.appendChild(element(isPreview ? "h3" : "h2", "", item.title || "広告"));
    card.appendChild(media);
    card.appendChild(caption);
    return card;
  }

  function showStatus(message) {
    if (!status) return;
    status.textContent = message;
    status.hidden = !message;
  }

  async function render() {
    try {
      const response = await fetch("./advertisements.json", { cache: "no-store" });
      if (!response.ok) throw new Error("HTTP " + response.status);
      const data = await response.json();
      if (!Array.isArray(data)) throw new Error("Advertisement list is not an array");
      const items = data.filter(item => item && Number.isSafeInteger(item.id) && item.id > 0);
      const visible = isPreview ? items.slice(0, 4) : items;
      grid.replaceChildren(...visible.map(makeCard));
      showStatus(visible.length ? "" : "現在、掲載広告はありません。");
    } catch (error) {
      grid.replaceChildren();
      showStatus("広告一覧を読み込めませんでした。時間をおいて再度ご確認ください。");
      console.warn("[negi-advertisements]", error);
    }
  }

  render();
})();

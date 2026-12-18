(function () {
  "use strict";
  const form = document.getElementById("tomato-variety-display-form");
  if (!form || !window.wp || !wp.media) return;
  const imageSettings = document.getElementById("variety-display-image-settings");
  const refreshMode = () => {
    if (imageSettings) imageSettings.hidden = form.querySelector('input[name="display_mode"]:checked')?.value !== "image";
  };
  form.querySelectorAll('input[name="display_mode"]').forEach(radio => radio.addEventListener("change", refreshMode));
  form.querySelectorAll("[data-variety-image-row]").forEach(row => {
    const input = row.querySelector("[data-variety-image-id]");
    const preview = row.querySelector("[data-variety-image-preview]");
    const remove = row.querySelector("[data-variety-image-remove]");
    row.querySelector("[data-variety-image-select]").addEventListener("click", () => {
      const frame = wp.media({
        title: "品種一覧画像を選択",
        button: { text: "この画像を使用" },
        library: { type: "image" },
        multiple: false
      });
      frame.on("open", () => {
        if (Number(input.value) > 0) frame.state().get("selection").add(wp.media.attachment(Number(input.value)));
      });
      frame.on("select", () => {
        const image = frame.state().get("selection").first()?.toJSON();
        if (!image || !image.id || image.type !== "image") return;
        input.value = String(image.id);
        const img = document.createElement("img");
        img.src = image.sizes?.medium?.url || image.url;
        img.alt = "";
        img.style.cssText = "display:block;max-width:480px;width:100%;height:auto";
        preview.replaceChildren(img);
        remove.hidden = false;
      });
      frame.open();
    });
    remove.addEventListener("click", () => {
      input.value = "0";
      preview.replaceChildren();
      remove.hidden = true;
    });
  });
  refreshMode();
})();

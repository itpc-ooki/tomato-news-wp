(() => {
  'use strict';

  const paper = window.__detectPaper?.();
  const campaign = Array.from(document.querySelectorAll('template[data-campaign-paper]'))
    .find((template) => template.dataset.campaignPaper === paper);
  if (!campaign) return;

  const expiresAt = Date.parse(campaign.dataset.expiresAt);
  if (!(Date.now() < expiresAt)) return;

  const banner = campaign.content.firstElementChild;
  campaign.replaceWith(campaign.content);

  function expireCampaign() {
    const remaining = expiresAt - Date.now();
    if (remaining <= 0) {
      banner.remove();
      return;
    }
    window.setTimeout(expireCampaign, Math.min(remaining, 2_147_483_647));
  }
  expireCampaign();
})();

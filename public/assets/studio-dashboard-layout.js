(() => {
  const root = document.querySelector('.workspace-main.dash-page.studio-home-enhanced');
  if (!root || root.querySelector('.studio-home-lower-layout')) return;

  const lower = root.querySelector('.studio-home-three');
  const bottom = root.querySelector('.studio-home-bottom');
  if (!lower || !bottom) return;

  const moneyCard = lower.querySelector('.studio-money-card');
  const lowerCards = Array.from(lower.children).filter((node) => node.classList?.contains('dash-card'));
  const statusCard = lowerCards.find((card) => card !== moneyCard && card.querySelector('.dash-status')) || lowerCards[0] || null;
  const priceCard = lowerCards.find((card) => card !== statusCard && card !== moneyCard) || null;
  const bottomCards = Array.from(bottom.children).filter((node) => node.classList?.contains('dash-card'));
  const suggestionCard = bottomCards.find((card) => card.querySelector('.dash-suggestion')) || bottomCards[0] || null;
  const recentCard = bottomCards.find((card) => card.querySelector('.dash-recent')) || bottomCards.find((card) => card !== suggestionCard) || null;

  if (!statusCard && !priceCard && !moneyCard && !suggestionCard && !recentCard) return;

  const layout = document.createElement('div');
  layout.className = 'studio-home-lower-layout';

  const left = document.createElement('div');
  left.className = 'studio-home-lower-left studio-home-three studio-home-bottom';
  if (statusCard) left.appendChild(statusCard);
  if (suggestionCard) left.appendChild(suggestionCard);

  const right = document.createElement('div');
  right.className = 'studio-home-lower-right';

  const top = document.createElement('div');
  top.className = 'studio-home-lower-top studio-home-three';
  if (priceCard) top.appendChild(priceCard);
  if (moneyCard) top.appendChild(moneyCard);
  if (top.children.length) right.appendChild(top);

  if (recentCard) {
    const recentWrap = document.createElement('div');
    recentWrap.className = 'studio-home-lower-recent studio-home-bottom';
    recentWrap.appendChild(recentCard);
    right.appendChild(recentWrap);
  }

  if (left.children.length) layout.appendChild(left);
  if (right.children.length) layout.appendChild(right);

  lower.replaceWith(layout);
  bottom.remove();
})();

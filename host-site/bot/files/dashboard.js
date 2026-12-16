(function () {
  'use strict';

  var search = document.getElementById('module-search');
  var cards = Array.prototype.slice.call(document.querySelectorAll('.module-card'));
  var groups = Array.prototype.slice.call(document.querySelectorAll('.module-group'));
  var noResults = document.getElementById('no-results');
  var result = document.getElementById('search-result');

  function normalize(value) {
    return String(value || '')
      .toLowerCase()
      .replace(/[\u064B-\u065F\u0670\u0640]/g, '')
      .replace(/[يى]/g, 'ی')
      .replace(/ك/g, 'ک')
      .replace(/[\u200c\u200f\u202a-\u202e]/g, '')
      .trim();
  }

  if (search) {
    search.addEventListener('input', function () {
      var query = normalize(search.value);
      var visible = 0;
      cards.forEach(function (card) {
        var matches = !query || normalize(card.getAttribute('data-search')).indexOf(query) !== -1;
        card.hidden = !matches;
        if (matches) visible += 1;
      });
      groups.forEach(function (group) {
        var hasCards = group.querySelector('.module-card:not([hidden])');
        group.hidden = !hasCards;
      });
      if (noResults) noResults.hidden = visible !== 0;
      if (result) result.textContent = query ? (visible ? visible + ' ابزار پیدا شد' : 'نتیجه‌ای پیدا نشد') : '';
    });
  }

  var mediaItems = document.querySelector('[name="settings[bot_auto_media_items]"]');
  var mediaFirst = document.querySelector('[name="settings[bot_auto_media_first]"]');
  function validateMediaCounts() {
    if (!mediaItems || !mediaFirst) return;
    var max = parseInt(mediaItems.value, 10);
    var first = parseInt(mediaFirst.value, 10);
    var invalid = !Number.isNaN(max) && !Number.isNaN(first) && first > max;
    mediaFirst.setCustomValidity(invalid ? 'تعداد شروع اولیه نباید از تعداد قابل بررسی بیشتر باشد.' : '');
  }
  if (mediaItems && mediaFirst) {
    mediaItems.addEventListener('input', validateMediaCounts);
    mediaFirst.addEventListener('input', validateMediaCounts);
  }

  if ('IntersectionObserver' in window) {
    var nav = Array.prototype.slice.call(document.querySelectorAll('.side-link[href^="#"]'));
    var targets = nav.map(function (item) {
      return document.querySelector(item.getAttribute('href'));
    }).filter(Boolean);
    var observer = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (!entry.isIntersecting) return;
        nav.forEach(function (item) {
          item.classList.toggle('is-active', item.getAttribute('href') === '#' + entry.target.id);
        });
      });
    }, { rootMargin: '-15% 0px -72% 0px', threshold: 0 });
    targets.forEach(function (target) { observer.observe(target); });
  }
}());

(() => {
  'use strict';

  const app = document.getElementById('cover-app');
  const form = document.getElementById('cover-form');
  const canvas = document.getElementById('cover-canvas');
  if (!app || !form || !canvas) return;

  const ctx = canvas.getContext('2d', { alpha: false });
  if (!ctx) return;

  const artistInput = document.getElementById('artist');
  const songInput = document.getElementById('song');
  const paletteInput = document.getElementById('palette');
  const variationInput = document.getElementById('variation');
  const targetInput = document.getElementById('target-post');
  const postSearch = document.getElementById('post-search');
  const attachInput = document.getElementById('attach-cover');
  const artistCount = document.getElementById('artist-count');
  const songCount = document.getElementById('song-count');
  const targetHelp = document.getElementById('target-help');
  const targetState = document.getElementById('target-state');
  const noPostResults = document.getElementById('no-post-results');
  const downloadButton = document.getElementById('download-cover');
  const saveButton = document.getElementById('save-cover');
  const status = document.getElementById('cover-status');
  const emptyState = document.getElementById('canvas-empty');
  const resultLink = document.getElementById('result-link');
  const paletteButtons = Array.from(document.querySelectorAll('[data-palette]'));
  const layoutButtons = Array.from(document.querySelectorAll('[data-variation]'));
  const busyControls = Array.from(form.querySelectorAll('input:not([type="hidden"]), select, button'));
  const W = 1080;
  const H = 1080;
  const PALETTE_NAMES = ['midnight', 'sunset', 'mint', 'rose', 'mono'];
  let ready = false;
  let busy = false;
  let fontLoadedWhileBusy = false;
  let renderTimer = 0;

  const palettes = {
    midnight: { a: '#090d1b', b: '#18274a', c: '#505d9c', accent: '#c5b8ff', glow: '#4ed9c8', text: '#fbfaff' },
    sunset:   { a: '#21131b', b: '#633247', c: '#bc7156', accent: '#ffd19a', glow: '#ff9878', text: '#fff9f2' },
    mint:     { a: '#071d1e', b: '#104344', c: '#287d71', accent: '#a6f2d9', glow: '#8adfa8', text: '#f2fffa' },
    rose:     { a: '#211624', b: '#593452', c: '#a85f78', accent: '#ffc1d5', glow: '#f095b7', text: '#fff8fc' },
    mono:     { a: '#10141a', b: '#303946', c: '#687481', accent: '#e3e8ed', glow: '#a9b8c8', text: '#fcfdff' }
  };
  const paletteLabels = {
    auto: 'هوشمند', midnight: 'نیمه‌شب', sunset: 'غروب', mint: 'زمردی', rose: 'رز', mono: 'تک‌رنگ'
  };
  const compositions = {
    1: { titleY: 520, artistY: 744, titleSize: 94, artistSize: 44 },
    2: { titleY: 560, artistY: 782, titleSize: 86, artistSize: 42 },
    3: { titleY: 455, artistY: 664, titleSize: 92, artistSize: 43 },
    4: { titleY: 605, artistY: 814, titleSize: 84, artistSize: 40 },
    5: { titleY: 500, artistY: 720, titleSize: 90, artistSize: 42 },
    6: { titleY: 550, artistY: 764, titleSize: 88, artistSize: 42 }
  };

  function hashString(value) {
    let hash = 2166136261;
    for (const char of String(value)) {
      hash ^= char.codePointAt(0);
      hash = Math.imul(hash, 16777619);
    }
    return hash >>> 0;
  }

  function randomFrom(seed) {
    let state = seed >>> 0;
    return () => {
      state += 0x6D2B79F5;
      let t = state;
      t = Math.imul(t ^ (t >>> 15), t | 1);
      t ^= t + Math.imul(t ^ (t >>> 7), t | 61);
      return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
    };
  }

  function rgba(hex, alpha) {
    const raw = String(hex).replace('#', '');
    const full = raw.length === 3 ? raw.split('').map(ch => ch + ch).join('') : raw;
    const value = parseInt(full, 16);
    return `rgba(${(value >> 16) & 255},${(value >> 8) & 255},${value & 255},${alpha})`;
  }

  function cleanText(value) {
    return String(value || '').replace(/[\u0000-\u001f\u007f]/g, ' ').replace(/\s+/g, ' ').trim();
  }

  function normalizeSearch(value) {
    return cleanText(value).toLocaleLowerCase().replace(/[يى]/g, 'ی').replace(/ك/g, 'ک');
  }

  function updateTextCounts() {
    if (artistCount) artistCount.textContent = `${Array.from(cleanText(artistInput.value)).length}/120`;
    if (songCount) songCount.textContent = `${Array.from(cleanText(songInput.value)).length}/120`;
  }

  function drawBackground(palette, seed) {
    const gradient = ctx.createLinearGradient(0, 0, W, H);
    gradient.addColorStop(0, palette.a);
    gradient.addColorStop(.53, palette.b);
    gradient.addColorStop(1, palette.c);
    ctx.fillStyle = gradient;
    ctx.fillRect(0, 0, W, H);

    const random = randomFrom(seed ^ 0xA17B4C21);
    for (let i = 0; i < 5; i++) {
      const x = random() * W;
      const y = random() * H;
      const radius = 170 + random() * 260;
      const glow = ctx.createRadialGradient(x, y, 0, x, y, radius);
      glow.addColorStop(0, rgba(i % 2 ? palette.glow : palette.accent, .13 + random() * .06));
      glow.addColorStop(1, rgba(palette.a, 0));
      ctx.fillStyle = glow;
      ctx.fillRect(Math.max(0, x - radius), Math.max(0, y - radius), Math.min(W, radius * 2), Math.min(H, radius * 2));
    }

    const vignette = ctx.createRadialGradient(W / 2, H / 2, 280, W / 2, H / 2, 760);
    vignette.addColorStop(0, 'rgba(4,6,14,0)');
    vignette.addColorStop(1, 'rgba(4,6,14,.36)');
    ctx.fillStyle = vignette;
    ctx.fillRect(0, 0, W, H);
  }

  function strokeEllipse(x, y, rx, ry, rotation, start, end, color, width) {
    ctx.beginPath();
    ctx.ellipse(x, y, rx, ry, rotation, start, end);
    ctx.strokeStyle = color;
    ctx.lineWidth = width;
    ctx.stroke();
  }

  function drawAbstractArtwork(palette, seed, variation) {
    const random = randomFrom(seed ^ (variation * 0x45D9F3B));
    const ink = rgba(palette.accent, .16);
    const mint = rgba(palette.glow, .12);
    ctx.save();

    if (variation === 1) {
      const cx = 205 + random() * 90;
      const cy = 255 + random() * 110;
      for (let i = 0; i < 9; i++) {
        strokeEllipse(cx, cy, 115 + i * 25, 190 + i * 18, -.45, .1, Math.PI * 1.62, i % 2 ? mint : ink, 2 + (i % 2));
      }
      ctx.beginPath(); ctx.arc(850, 225, 120 + random() * 70, 0, Math.PI * 2);
      ctx.fillStyle = rgba(palette.glow, .08); ctx.fill();
    } else if (variation === 2) {
      ctx.save(); ctx.translate(W / 2, H / 2); ctx.rotate(-.56);
      for (let i = 0; i < 6; i++) {
        const x = -650 + i * 220;
        const band = ctx.createLinearGradient(x, -650, x + 160, 650);
        band.addColorStop(0, rgba(palette.accent, 0));
        band.addColorStop(.5, rgba(i % 2 ? palette.glow : palette.accent, .14));
        band.addColorStop(1, rgba(palette.accent, 0));
        ctx.fillStyle = band; ctx.fillRect(x, -650, 128, 1300);
      }
      ctx.restore();
      strokeEllipse(820, 300, 230, 120, .25, 0, Math.PI * 1.8, mint, 3);
    } else if (variation === 3) {
      const cx = 840, cy = 235;
      for (let i = 0; i < 7; i++) {
        strokeEllipse(cx, cy, 95 + i * 31, 95 + i * 31, 0, Math.PI * .05, Math.PI * 1.76, i % 2 ? mint : ink, 2);
      }
      for (let i = 0; i < 4; i++) {
        const x = 155 + i * 72;
        ctx.beginPath(); ctx.arc(x, 790 + random() * 55, 11 + random() * 17, 0, Math.PI * 2);
        ctx.fillStyle = rgba(palette.glow, .12); ctx.fill();
      }
    } else if (variation === 4) {
      for (let i = 0; i < 8; i++) {
        const x = 100 + i * 130;
        ctx.beginPath(); ctx.moveTo(x, 120); ctx.bezierCurveTo(x - 70, 390, x + 90, 620, x + 20, 950);
        ctx.strokeStyle = i % 2 ? mint : ink; ctx.lineWidth = 2 + (i % 3); ctx.stroke();
      }
      ctx.beginPath(); ctx.arc(850, 260, 190, 0, Math.PI * 2);
      ctx.fillStyle = rgba(palette.accent, .055); ctx.fill();
    } else if (variation === 5) {
      for (let i = 0; i < 6; i++) {
        ctx.beginPath();
        ctx.moveTo(-80, 210 + i * 72);
        ctx.bezierCurveTo(270, 30 + i * 58, 620, 470 + i * 31, 1160, 190 + i * 80);
        ctx.strokeStyle = i % 2 ? mint : ink; ctx.lineWidth = 3; ctx.stroke();
      }
      strokeEllipse(280, 810, 210, 100, -.35, .1, Math.PI * 1.9, rgba(palette.glow, .13), 4);
    } else {
      const points = [[-100, 290], [360, -80], [790, 115], [1180, 470], [700, 910], [240, 850]];
      ctx.beginPath(); ctx.moveTo(points[0][0], points[0][1]);
      points.slice(1).forEach((point, index) => {
        const bend = (index % 2 ? -1 : 1) * (40 + random() * 90);
        ctx.quadraticCurveTo(point[0] + bend, point[1] - bend, point[0], point[1]);
      });
      ctx.closePath(); ctx.fillStyle = rgba(palette.glow, .06); ctx.fill();
      for (let i = 0; i < 5; i++) {
        strokeEllipse(820, 250, 120 + i * 38, 210 + i * 16, .56, .15, Math.PI * 1.55, i % 2 ? mint : ink, 2);
      }
    }

    // A soft middle veil keeps the official title easy to read without a label or badge.
    const veil = ctx.createRadialGradient(W / 2, 570, 100, W / 2, 570, 560);
    veil.addColorStop(0, 'rgba(9,11,22,.25)');
    veil.addColorStop(1, 'rgba(9,11,22,0)');
    ctx.fillStyle = veil; ctx.fillRect(0, 0, W, H);
    ctx.restore();
  }

  function longWordLines(word, maxWidth) {
    const chars = Array.from(word);
    const lines = [];
    let line = '';
    for (const char of chars) {
      const candidate = line + char;
      if (line && ctx.measureText(candidate).width > maxWidth) {
        lines.push(line); line = char;
      } else {
        line = candidate;
      }
    }
    if (line) lines.push(line);
    return lines;
  }

  function wrapText(text, maxWidth, fontSize, maxLines) {
    ctx.font = `800 ${fontSize}px AhangbanYekan, Tahoma, sans-serif`;
    ctx.direction = 'rtl';
    ctx.textAlign = 'center';
    const words = cleanText(text).split(' ').filter(Boolean);
    const lines = [];
    let line = '';
    for (const word of words) {
      const candidate = line ? `${line} ${word}` : word;
      if (ctx.measureText(candidate).width <= maxWidth) { line = candidate; continue; }
      if (line) lines.push(line);
      if (ctx.measureText(word).width <= maxWidth) {
        line = word;
      } else {
        const parts = longWordLines(word, maxWidth);
        line = parts.pop() || '';
        lines.push(...parts);
      }
      if (lines.length >= maxLines) return null;
    }
    if (line) lines.push(line);
    return lines.length && lines.length <= maxLines ? lines : null;
  }

  function drawFittedText(text, maxWidth, centerY, maxLines, startingSize, minSize, color, weight = 800) {
    let chosen = null;
    let size = startingSize;
    for (; size >= minSize; size -= 2) {
      chosen = wrapText(text, maxWidth, size, maxLines);
      if (chosen) break;
    }
    if (!chosen) {
      for (size = Math.max(18, minSize - 2); size >= 18; size -= 2) {
        chosen = wrapText(text, maxWidth, size, maxLines + 2);
        if (chosen) break;
      }
    }
    if (!chosen) {
      size = 18;
      chosen = wrapText(text, maxWidth, size, 8) || [cleanText(text)];
    }
    ctx.save();
    ctx.direction = 'rtl';
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    ctx.font = `${weight} ${size}px AhangbanYekan, Tahoma, sans-serif`;
    ctx.fillStyle = color;
    ctx.shadowColor = 'rgba(0,0,0,.24)';
    ctx.shadowBlur = 18;
    ctx.shadowOffsetY = 4;
    const lineHeight = size * 1.36;
    const top = centerY - ((chosen.length - 1) * lineHeight) / 2;
    chosen.forEach((line, index) => ctx.fillText(line, W / 2, top + index * lineHeight, maxWidth));
    ctx.restore();
    return { lines: chosen, size, height: chosen.length * lineHeight };
  }

  function drawAccent(palette, variation, artistY) {
    const width = variation % 2 ? 76 : 54;
    const y = artistY - 56;
    const gradient = ctx.createLinearGradient(W / 2 - width / 2, y, W / 2 + width / 2, y);
    gradient.addColorStop(0, rgba(palette.accent, .1));
    gradient.addColorStop(.5, rgba(palette.accent, .75));
    gradient.addColorStop(1, rgba(palette.glow, .1));
    ctx.save(); ctx.strokeStyle = gradient; ctx.lineWidth = 3; ctx.lineCap = 'round';
    ctx.beginPath(); ctx.moveTo(W / 2 - width / 2, y); ctx.lineTo(W / 2 + width / 2, y); ctx.stroke(); ctx.restore();
  }

  function drawCover() {
    const artist = cleanText(artistInput.value);
    const song = cleanText(songInput.value);
    const hasNames = artist.length > 0 && song.length > 0;
    emptyState.hidden = hasNames;
    if (!hasNames) { ready = false; return false; }

    const variation = Math.max(1, Math.min(6, parseInt(variationInput.value, 10) || 1));
    const requestedPalette = paletteInput.value || 'auto';
    const trackSeed = hashString(`${artist}\u001f${song}`);
    const seed = hashString(`${artist}\u001f${song}\u001f${variation}`);
    const paletteKey = requestedPalette === 'auto' ? PALETTE_NAMES[trackSeed % PALETTE_NAMES.length] : requestedPalette;
    const palette = palettes[paletteKey] || palettes.midnight;
    const layout = compositions[variation] || compositions[1];

    ctx.save();
    ctx.clearRect(0, 0, W, H);
    drawBackground(palette, seed);
    drawAbstractArtwork(palette, seed, variation);
    const title = drawFittedText(song, 850, layout.titleY, 3, layout.titleSize, 54, palette.text, 800);
    let artistY = Math.max(layout.artistY, layout.titleY + title.height / 2 + 58);
    if (artistY > 895) artistY = 895;
    drawAccent(palette, variation, artistY);
    drawFittedText(artist, 810, artistY, 2, layout.artistSize, 29, palette.accent, 700);
    ctx.restore();

    canvas.setAttribute('aria-label', `کاور ${song} از ${artist}`);
    ready = true;
    return { palette: paletteKey, variation, titleLines: title.lines.length };
  }

  function scheduleRender() {
    if (busy) return;
    window.clearTimeout(renderTimer);
    renderTimer = window.setTimeout(() => {
      const result = drawCover();
      if (result) {
        status.textContent = `پیش‌نمایش آماده · ${paletteLabels[result.palette] || 'رنگ‌بندی سفارشی'} · چینش ${String(result.variation).padStart(2, '0')}`;
        status.className = 'live-status';
        resultLink.hidden = true;
      } else {
        status.textContent = 'نام خواننده و نام آهنگ را وارد کنید تا پیش‌نمایش ساخته شود.';
        status.className = 'live-status';
        resultLink.hidden = true;
      }
    }, 45);
  }

  function selectedTarget() {
    return targetInput.options[targetInput.selectedIndex] || null;
  }

  function refreshAttachmentControls(autoselect = false) {
    const option = selectedTarget();
    const targetId = parseInt(targetInput.value, 10) || 0;
    const existingThumb = option ? parseInt(option.dataset.thumb || '0', 10) || 0 : 0;
    const hasTarget = targetId > 0;

    attachInput.disabled = !hasTarget;
    if (!hasTarget) attachInput.checked = false;
    if (autoselect) attachInput.checked = hasTarget && existingThumb === 0;

    if (targetState) {
      targetState.textContent = !hasTarget ? 'بدون پست مقصد' : (existingThumb > 0 ? 'پست کاور دارد' : 'پست بدون کاور');
      targetState.className = `target-state${existingThumb > 0 ? ' has-cover' : ''}`;
    }
    if (targetHelp) {
      targetHelp.textContent = !hasTarget
        ? 'برای ثبت تصویر شاخص، ابتدا یک پست انتخاب کنید؛ ذخیره و دریافت PNG بدون انتخاب پست هم امکان‌پذیر است.'
        : existingThumb > 0
          ? 'این پست کاور دارد؛ جایگزینی نیازمند تأیید جداگانه است و تصویر قبلی حذف نمی‌شود.'
          : 'پست انتخاب‌شده کاور ندارد؛ با فعال‌کردن گزینه، خروجی به‌عنوان تصویر شاخص ثبت می‌شود.';
    }
  }

  function filterPosts() {
    const query = normalizeSearch(postSearch ? postSearch.value : '');
    let visible = 0;
    Array.from(targetInput.options).forEach((option, index) => {
      if (index === 0) { option.hidden = false; return; }
      const haystack = normalizeSearch(`${option.textContent} ${option.dataset.search || ''}`);
      const match = query === '' || haystack.includes(query);
      option.hidden = !match && !option.selected;
      if (match) visible++;
    });
    if (noPostResults) noPostResults.hidden = visible > 0 || query === '';
  }

  function setBusy(isBusy) {
    busy = isBusy;
    busyControls.forEach(control => { control.disabled = isBusy; });
    if (!isBusy) refreshAttachmentControls(false);
  }

  function safeFilename() {
    const artist = cleanText(artistInput.value) || 'Artist';
    const song = cleanText(songInput.value) || 'Song';
    return `${artist} - ${song} - Ahangban.png`.replace(/[\\/:*?"<>|\u0000-\u001f]/g, '-').slice(0, 180);
  }

  function canvasBlob() {
    return new Promise((resolve, reject) => {
      if (!ready) return reject(new Error('ابتدا نام خواننده و آهنگ را کامل کنید.'));
      canvas.toBlob(blob => blob ? resolve(blob) : reject(new Error('ساخت PNG در مرورگر انجام نشد.')), 'image/png');
    });
  }

  async function downloadPng() {
    window.clearTimeout(renderTimer);
    const result = drawCover();
    if (!result) {
      status.textContent = 'برای دریافت PNG، نام خواننده و آهنگ را کامل کنید.';
      status.className = 'live-status is-error';
      return;
    }
    const filename = safeFilename();
    setBusy(true);
    status.textContent = 'در حال آماده‌سازی فایل PNG…';
    status.className = 'live-status';

    try {
      const blob = await canvasBlob();
      const url = URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = url;
      link.download = filename;
      document.body.appendChild(link);
      link.click();
      link.remove();
      window.setTimeout(() => URL.revokeObjectURL(url), 1200);
      status.textContent = 'PNG آماده و دانلود شد.';
      status.className = 'live-status is-success';
    } catch (error) {
      status.textContent = error.message || 'دریافت PNG انجام نشد.';
      status.className = 'live-status is-error';
    } finally {
      setBusy(false);
      if (fontLoadedWhileBusy) { fontLoadedWhileBusy = false; drawCover(); }
    }
  }

  async function savePng(event) {
    event.preventDefault();
    window.clearTimeout(renderTimer);
    const design = drawCover();
    if (!design) {
      status.textContent = 'ابتدا نام خواننده و آهنگ را کامل کنید.';
      status.className = 'live-status is-error';
      return;
    }

    const option = selectedTarget();
    const existingThumb = option ? parseInt(option.dataset.thumb || '0', 10) || 0 : 0;
    const attach = attachInput.checked;
    const artist = cleanText(artistInput.value);
    const song = cleanText(songInput.value);
    const palette = paletteInput.value || 'auto';
    const variation = variationInput.value || '1';
    const postId = targetInput.value || '0';
    const filename = safeFilename();
    let replaceExisting = false;

    if (attach && existingThumb > 0) {
      replaceExisting = window.confirm('این پست کاور دارد. کاور تازه جایگزین شود؟ نسخهٔ قبلی در کتابخانه می‌ماند و حذف نمی‌شود.');
      if (!replaceExisting) return;
    }

    setBusy(true);
    status.textContent = 'در حال ساخت PNG و ذخیره…';
    status.className = 'live-status';
    resultLink.hidden = true;

    try {
      const blob = await canvasBlob();
      const data = new FormData();
      data.append('bm_cover_action', 'save');
      data.append('_bm_cover_nonce', app.dataset.nonce || '');
      data.append('artist', artist);
      data.append('song', song);
      data.append('palette', palette);
      data.append('variation', variation);
      data.append('post_id', postId);
      data.append('attach', attach ? '1' : '0');
      data.append('replace', replaceExisting ? '1' : '0');
      data.append('cover', blob, filename);

      const response = await fetch(app.dataset.endpoint || window.location.href, {
        method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' }, body: data
      });
      let result;
      try { result = await response.json(); }
      catch (_) { throw new Error('پاسخ سرور خوانده نشد؛ ورود پنل یا خطای هاست را بررسی کنید.'); }
      if (!response.ok || !result.success) throw new Error(result.message || 'ذخیره انجام نشد.');

      status.textContent = result.message || 'کاور ذخیره شد.';
      status.className = 'live-status is-success';
      resultLink.replaceChildren();
      const text = document.createElement('span');
      text.textContent = `رسانهٔ #${result.attachment_id} ذخیره شد`;
      resultLink.appendChild(text);
      if (result.attachment_url) {
        const link = document.createElement('a');
        link.href = result.attachment_url;
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
        link.textContent = 'نمایش PNG';
        resultLink.appendChild(link);
      }
      resultLink.hidden = false;

      if (result.featured && result.post_id && option) {
        option.dataset.thumb = String(result.attachment_id);
      }
    } catch (error) {
      status.textContent = error.message || 'ذخیره انجام نشد.';
      status.className = 'live-status is-error';
    } finally {
      setBusy(false);
      if (fontLoadedWhileBusy) { fontLoadedWhileBusy = false; drawCover(); }
    }
  }

  targetInput.addEventListener('change', () => {
    const option = selectedTarget();
    const selected = (parseInt(targetInput.value, 10) || 0) > 0;
    artistInput.value = selected && option ? option.dataset.artist || '' : '';
    songInput.value = selected && option ? option.dataset.song || '' : '';
    updateTextCounts();
    refreshAttachmentControls(true);
    scheduleRender();
  });
  if (postSearch) {
    postSearch.addEventListener('input', filterPosts);
    postSearch.addEventListener('keydown', event => {
      if (event.key === 'Enter') event.preventDefault();
    });
  }

  paletteButtons.forEach(button => {
    button.addEventListener('click', () => {
      const value = button.dataset.palette || 'auto';
      paletteInput.value = value;
      paletteButtons.forEach(item => {
        const active = item === button;
        item.classList.toggle('is-active', active);
        item.setAttribute('aria-pressed', active ? 'true' : 'false');
      });
      scheduleRender();
    });
  });
  layoutButtons.forEach(button => {
    button.addEventListener('click', () => {
      const value = Math.max(1, Math.min(6, parseInt(button.dataset.variation, 10) || 1));
      variationInput.value = String(value);
      layoutButtons.forEach(item => {
        const active = item === button;
        item.classList.toggle('is-active', active);
        item.setAttribute('aria-pressed', active ? 'true' : 'false');
      });
      scheduleRender();
    });
  });

  [artistInput, songInput].forEach(input => {
    input.addEventListener('input', () => { updateTextCounts(); scheduleRender(); });
    input.addEventListener('change', () => { updateTextCounts(); scheduleRender(); });
  });
  downloadButton.addEventListener('click', downloadPng);
  form.addEventListener('submit', savePng);

  const font = new FontFace('AhangbanYekan', `url(${JSON.stringify(app.dataset.font || '')})`, { style: 'normal', weight: '400' });
  font.load().then(loaded => {
    document.fonts.add(loaded);
    if (busy) fontLoadedWhileBusy = true;
    else scheduleRender();
  }).catch(() => scheduleRender());
  filterPosts();
  updateTextCounts();
  refreshAttachmentControls(false);
  scheduleRender();
})();

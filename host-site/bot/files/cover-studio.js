(() => {
  'use strict';

  const app = document.getElementById('cover-app');
  const form = document.getElementById('cover-form');
  const canvas = document.getElementById('cover-canvas');
  if (!app || !form || !canvas) return;

  const ctx = canvas.getContext('2d', { alpha: false });
  const artistInput = document.getElementById('artist');
  const songInput = document.getElementById('song');
  const paletteInput = document.getElementById('palette');
  const variationInput = document.getElementById('variation');
  const targetInput = document.getElementById('target-post');
  const attachInput = document.getElementById('attach-cover');
  const replaceInput = document.getElementById('replace-cover');
  const replaceRow = document.getElementById('replace-row');
  const downloadButton = document.getElementById('download-cover');
  const saveButton = document.getElementById('save-cover');
  const status = document.getElementById('cover-status');
  const emptyState = document.getElementById('canvas-empty');
  const resultLink = document.getElementById('result-link');
  const W = 1080;
  const H = 1080;
  let ready = false;
  let renderTimer = 0;

  const palettes = {
    midnight: { a: '#11152b', b: '#29235c', c: '#6658c4', accent: '#b6a5ff', glow: '#50d9d0', text: '#fbfaff' },
    sunset:   { a: '#271629', b: '#713a4a', c: '#bd7654', accent: '#ffd292', glow: '#ff896b', text: '#fff9f2' },
    mint:     { a: '#0d2827', b: '#174f52', c: '#288d82', accent: '#9af0d9', glow: '#a0e897', text: '#f4fffb' },
    rose:     { a: '#2a1830', b: '#713d67', c: '#b66d84', accent: '#ffbdd4', glow: '#ef95b8', text: '#fff8fc' },
    mono:     { a: '#11151d', b: '#343d4a', c: '#667283', accent: '#e2e7ef', glow: '#9db0c8', text: '#fcfdff' }
  };
  const paletteNames = Object.keys(palettes);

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
    const number = parseInt(full, 16);
    return `rgba(${(number >> 16) & 255},${(number >> 8) & 255},${number & 255},${alpha})`;
  }

  function cleanText(value) {
    return String(value || '').replace(/[\u0000-\u001f\u007f]/g, ' ').replace(/\s+/g, ' ').trim();
  }

  function fitRoundedRect(x, y, width, height, radius) {
    const r = Math.min(radius, width / 2, height / 2);
    ctx.beginPath();
    ctx.moveTo(x + r, y);
    ctx.arcTo(x + width, y, x + width, y + height, r);
    ctx.arcTo(x + width, y + height, x, y + height, r);
    ctx.arcTo(x, y + height, x, y, r);
    ctx.arcTo(x, y, x + width, y, r);
    ctx.closePath();
  }

  function longWordLines(word, maxWidth) {
    const segments = Array.from(word);
    const lines = [];
    let line = '';
    for (const segment of segments) {
      const test = line + segment;
      if (line && ctx.measureText(test).width > maxWidth) {
        lines.push(line);
        line = segment;
      } else {
        line = test;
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
      if (ctx.measureText(candidate).width <= maxWidth) {
        line = candidate;
        continue;
      }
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
    return lines.length <= maxLines ? lines : null;
  }

  function drawFittedText(text, maxWidth, centerY, maxLines, startingSize, minSize, color) {
    let chosen = null;
    let size = startingSize;
    for (; size >= minSize; size -= 3) {
      chosen = wrapText(text, maxWidth, size, maxLines);
      if (chosen) break;
    }
    if (!chosen) {
      size = minSize;
      chosen = wrapText(text, maxWidth, size, 5) || [cleanText(text).slice(0, 36)];
    }
    ctx.save();
    ctx.direction = 'rtl';
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    ctx.font = `800 ${size}px AhangbanYekan, Tahoma, sans-serif`;
    ctx.fillStyle = color;
    ctx.shadowColor = 'rgba(0,0,0,.22)';
    ctx.shadowBlur = 20;
    ctx.shadowOffsetY = 5;
    const lineHeight = size * 1.42;
    const top = centerY - ((chosen.length - 1) * lineHeight) / 2;
    chosen.forEach((line, index) => ctx.fillText(line, W / 2, top + index * lineHeight, maxWidth));
    ctx.restore();
    return { lines: chosen, size };
  }

  function drawBackground(palette, seed) {
    const gradient = ctx.createLinearGradient(0, 0, W, H);
    gradient.addColorStop(0, palette.a);
    gradient.addColorStop(.52, palette.b);
    gradient.addColorStop(1, palette.c);
    ctx.fillStyle = gradient;
    ctx.fillRect(0, 0, W, H);

    const random = randomFrom(seed ^ 0xA17B4C21);
    for (let i = 0; i < 5; i++) {
      const x = random() * W;
      const y = random() * H;
      const radius = 150 + random() * 310;
      const glow = ctx.createRadialGradient(x, y, 0, x, y, radius);
      glow.addColorStop(0, rgba(i % 2 ? palette.glow : palette.accent, .2 + random() * .08));
      glow.addColorStop(1, rgba(palette.a, 0));
      ctx.fillStyle = glow;
      ctx.fillRect(Math.max(0, x - radius), Math.max(0, y - radius), Math.min(W, radius * 2), Math.min(H, radius * 2));
    }

    // Fine, low-contrast grid gives the abstract art a designed/editorial texture.
    ctx.save();
    ctx.strokeStyle = 'rgba(255,255,255,.035)';
    ctx.lineWidth = 1;
    for (let x = 54; x < W; x += 54) {
      ctx.beginPath(); ctx.moveTo(x, 0); ctx.lineTo(x, H); ctx.stroke();
    }
    for (let y = 54; y < H; y += 54) {
      ctx.beginPath(); ctx.moveTo(0, y); ctx.lineTo(W, y); ctx.stroke();
    }
    ctx.restore();
  }

  function drawGeometry(palette, seed, variation) {
    const random = randomFrom(seed ^ (variation * 0x45D9F3B));
    const centerX = 190 + random() * 700;
    const centerY = 180 + random() * 680;
    const baseRadius = 230 + random() * 180;

    ctx.save();
    ctx.translate(centerX, centerY);
    ctx.rotate((random() - .5) * .7);
    for (let ring = 0; ring < 7; ring++) {
      ctx.beginPath();
      ctx.ellipse(0, 0, baseRadius + ring * 24, baseRadius * (.57 + ring * .045), random() * Math.PI, .1, Math.PI * 1.78);
      ctx.strokeStyle = rgba(ring % 2 ? palette.glow : palette.accent, .08 + (ring % 3) * .025);
      ctx.lineWidth = 2 + (ring % 2);
      ctx.stroke();
    }
    ctx.restore();

    // A few large, translucent discs and a broken spectrum ring.
    for (let i = 0; i < 4; i++) {
      const x = random() * W;
      const y = random() * H;
      const radius = 20 + random() * 100;
      const disc = ctx.createRadialGradient(x - radius * .3, y - radius * .35, 0, x, y, radius);
      disc.addColorStop(0, rgba(i % 2 ? palette.accent : palette.glow, .15));
      disc.addColorStop(1, rgba(palette.a, .01));
      ctx.fillStyle = disc;
      ctx.beginPath(); ctx.arc(x, y, radius, 0, Math.PI * 2); ctx.fill();
    }

    const orbitX = 760 + random() * 100;
    const orbitY = 260 + random() * 440;
    ctx.save();
    ctx.strokeStyle = rgba(palette.accent, .28);
    ctx.lineWidth = 3;
    ctx.beginPath();
    ctx.arc(orbitX, orbitY, 178, random() * Math.PI, Math.PI * 1.85);
    ctx.stroke();
    ctx.strokeStyle = rgba(palette.glow, .2);
    ctx.lineWidth = 1.5;
    ctx.beginPath();
    ctx.arc(orbitX, orbitY, 208, Math.PI * .1, Math.PI * 1.1);
    ctx.stroke();
    ctx.restore();

    // Small star points are deterministic for the same song and layout variation.
    ctx.fillStyle = rgba(palette.text, .3);
    for (let i = 0; i < 26; i++) {
      const x = 70 + random() * 940;
      const y = 70 + random() * 940;
      const radius = .8 + random() * 2.1;
      ctx.beginPath(); ctx.arc(x, y, radius, 0, Math.PI * 2); ctx.fill();
    }
  }

  function drawWave(palette, seed, variation) {
    const random = randomFrom(seed ^ (variation * 0x91E10DA5));
    ctx.save();
    ctx.globalAlpha = .18;
    ctx.lineWidth = 2;
    for (let line = 0; line < 5; line++) {
      const base = 770 + line * 12;
      ctx.beginPath();
      for (let x = 0; x <= W; x += 12) {
        const y = base + Math.sin((x / (65 + line * 13)) + random() * .025) * (11 + line * 3) + Math.cos(x / 110 + line) * 7;
        if (x === 0) ctx.moveTo(x, y); else ctx.lineTo(x, y);
      }
      ctx.strokeStyle = line % 2 ? palette.glow : palette.accent;
      ctx.stroke();
    }
    ctx.restore();
  }

  function drawSpectrum(palette, seed, variation) {
    const random = randomFrom(seed ^ (variation * 0x9E3779B9));
    const count = 48;
    const barWidth = 8;
    const gap = 8;
    const total = count * (barWidth + gap) - gap;
    const start = (W - total) / 2;
    const baseY = 919;
    const gradient = ctx.createLinearGradient(start, baseY - 70, start + total, baseY);
    gradient.addColorStop(0, palette.accent);
    gradient.addColorStop(.52, palette.glow);
    gradient.addColorStop(1, rgba(palette.text, .72));
    ctx.fillStyle = gradient;
    for (let i = 0; i < count; i++) {
      const wave = Math.abs(Math.sin((i + variation * 2) * .29) * Math.cos(i * .11));
      const height = 5 + wave * 47 + random() * 12;
      const x = start + i * (barWidth + gap);
      fitRoundedRect(x, baseY - height, barWidth, height, 4);
      ctx.fill();
    }
  }

  function drawBrand(palette) {
    ctx.save();
    ctx.textAlign = 'right';
    ctx.direction = 'rtl';
    ctx.textBaseline = 'middle';
    ctx.font = '800 43px AhangbanYekan, Tahoma, sans-serif';
    ctx.fillStyle = palette.text;
    ctx.fillText('آهنگ‌بان', 981, 96);
    ctx.textAlign = 'left';
    ctx.direction = 'ltr';
    ctx.font = '700 12px Arial, sans-serif';
    ctx.fillStyle = rgba(palette.text, .72);
    ctx.letterSpacing = '2px';
    ctx.fillText('ORIGINAL ARTWORK', 92, 95);

    ctx.strokeStyle = rgba(palette.text, .35);
    ctx.lineWidth = 2;
    ctx.beginPath(); ctx.moveTo(94, 137); ctx.lineTo(986, 137); ctx.stroke();

    ctx.textAlign = 'center';
    ctx.direction = 'rtl';
    ctx.font = '700 18px AhangbanYekan, Tahoma, sans-serif';
    ctx.fillStyle = rgba(palette.text, .72);
    ctx.fillText('طراحی اختصاصی برای هر قطعه', W / 2, 991);
    ctx.restore();
  }

  function drawCard(palette) {
    const x = 88, y = 330, width = 904, height = 480;
    const shade = ctx.createLinearGradient(x, y, x + width, y + height);
    shade.addColorStop(0, 'rgba(10,12,23,.35)');
    shade.addColorStop(1, 'rgba(12,14,26,.16)');
    fitRoundedRect(x, y, width, height, 52);
    ctx.fillStyle = shade;
    ctx.fill();
    ctx.strokeStyle = 'rgba(255,255,255,.2)';
    ctx.lineWidth = 2;
    ctx.stroke();

    ctx.beginPath();
    ctx.fillStyle = palette.accent;
    ctx.arc(W / 2, y + 72, 5, 0, Math.PI * 2);
    ctx.fill();
    ctx.textAlign = 'center';
    ctx.direction = 'ltr';
    ctx.textBaseline = 'middle';
    ctx.font = '700 13px Arial, sans-serif';
    ctx.letterSpacing = '2.5px';
    ctx.fillStyle = rgba(palette.text, .72);
    ctx.fillText('AHANGBAN  /  SINGLE', W / 2, y + 72);
  }

  function drawCover() {
    if (!ctx) return false;
    const artist = cleanText(artistInput.value);
    const song = cleanText(songInput.value);
    const hasNames = artist.length > 0 && song.length > 0;
    emptyState.hidden = hasNames;
    if (!hasNames) {
      ready = false;
      return false;
    }

    const variation = Math.max(1, Math.min(8, parseInt(variationInput.value, 10) || 1));
    const seed = hashString(`${artist}\u001f${song}\u001f${variation}`);
    const requestedPalette = paletteInput.value;
    const paletteKey = requestedPalette === 'auto' ? paletteNames[seed % paletteNames.length] : requestedPalette;
    const palette = palettes[paletteKey] || palettes.midnight;

    ctx.save();
    ctx.clearRect(0, 0, W, H);
    drawBackground(palette, seed);
    drawGeometry(palette, seed, variation);
    drawWave(palette, seed, variation);
    drawCard(palette);

    const title = drawFittedText(song, 790, 548, 3, 92, 54, palette.text);
    const artistSize = artist.length > 38 ? 33 : artist.length > 25 ? 39 : 47;
    ctx.save();
    ctx.direction = 'rtl';
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    ctx.font = `700 ${artistSize}px AhangbanYekan, Tahoma, sans-serif`;
    ctx.fillStyle = palette.accent;
    ctx.shadowColor = 'rgba(0,0,0,.2)';
    ctx.shadowBlur = 12;
    ctx.fillText(artist, W / 2, 706, 790);
    ctx.restore();

    drawSpectrum(palette, seed, variation);
    drawBrand(palette);
    ctx.restore();
    canvas.setAttribute('aria-label', `کاور اختصاصی ${song} از ${artist}، طراحی آهنگ‌بان`);
    ready = true;
    return { palette: paletteKey, variation, titleLines: title.lines.length };
  }

  function scheduleRender() {
    window.clearTimeout(renderTimer);
    renderTimer = window.setTimeout(() => {
      const result = drawCover();
      if (result) {
        status.textContent = `پیش‌نمایش آماده است · رنگ‌بندی ${result.palette} · طرح ${result.variation}`;
        status.className = 'live-status';
        resultLink.hidden = true;
      } else {
        status.textContent = 'نام خواننده و نام آهنگ را وارد کنید تا پیش‌نمایش ساخته شود.';
        status.className = 'live-status';
      }
    }, 50);
  }

  function selectedTarget() {
    return targetInput.options[targetInput.selectedIndex] || null;
  }

  function refreshAttachmentControls(allowAutocheck = false) {
    const option = selectedTarget();
    const targetId = parseInt(targetInput.value, 10) || 0;
    const existingThumb = option ? parseInt(option.dataset.thumb || '0', 10) || 0 : 0;
    const hasTarget = targetId > 0;

    attachInput.disabled = !hasTarget;
    replaceRow.hidden = !(hasTarget && existingThumb > 0);
    replaceInput.disabled = replaceRow.hidden;
    if (replaceRow.hidden) replaceInput.checked = false;

    if (allowAutocheck) {
      attachInput.checked = hasTarget && existingThumb === 0;
      if (existingThumb > 0) attachInput.checked = false;
    }
    if (!hasTarget) attachInput.checked = false;

    const targetHelp = document.getElementById('target-help');
    if (targetHelp) {
      if (!hasTarget) {
        targetHelp.textContent = 'با انتخاب یک پست، نام خواننده و آهنگ از متای همان پست پیش‌پر می‌شود. پست‌های دارای کاور با انتخاب صریح قابل جایگزینی‌اند و تصویر قبلی حذف نمی‌شود.';
      } else if (existingThumb > 0) {
        targetHelp.textContent = `پست #${targetId} کاور فعلی دارد؛ جایگزینی فقط با دو تأیید صریح انجام می‌شود و تصویر قبلی در رسانه‌ها حفظ می‌ماند.`;
      } else {
        targetHelp.textContent = `پست #${targetId} کاور ندارد؛ می‌توانید PNG را با تأیید همین فرم به‌عنوان تصویر شاخص ثبت کنید.`;
      }
    }
  }

  function safeFilename() {
    const artist = cleanText(artistInput.value) || 'Artist';
    const song = cleanText(songInput.value) || 'Song';
    return `${artist} - ${song} - Ahangban.png`.replace(/[\\/:*?"<>|\u0000-\u001f]/g, '-').slice(0, 180);
  }

  function canvasBlob() {
    return new Promise((resolve, reject) => {
      if (!ready) return reject(new Error('ابتدا خواننده و نام آهنگ را وارد کنید.'));
      canvas.toBlob(blob => blob ? resolve(blob) : reject(new Error('ساخت فایل PNG در مرورگر انجام نشد.')), 'image/png');
    });
  }

  async function downloadPng() {
    try {
      const blob = await canvasBlob();
      const url = URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = url;
      link.download = safeFilename();
      document.body.appendChild(link);
      link.click();
      link.remove();
      window.setTimeout(() => URL.revokeObjectURL(url), 1200);
      status.textContent = 'فایل PNG آماده و دانلود شد.';
      status.className = 'live-status is-success';
    } catch (error) {
      status.textContent = error.message || 'دریافت PNG انجام نشد.';
      status.className = 'live-status is-error';
    }
  }

  async function savePng(event) {
    event.preventDefault();
    if (!ready) {
      status.textContent = 'ابتدا نام خواننده و آهنگ را کامل کنید.';
      status.className = 'live-status is-error';
      return;
    }
    if (replaceInput.checked && !window.confirm('کاور فعلی جایگزین شود؟ تصویر قبلی حذف نمی‌شود و در رسانه‌های وردپرس باقی می‌ماند.')) return;

    saveButton.disabled = true;
    downloadButton.disabled = true;
    status.textContent = 'در حال ساخت PNG و ذخیره در کتابخانه‌ی رسانه…';
    status.className = 'live-status';
    resultLink.hidden = true;

    try {
      const blob = await canvasBlob();
      const data = new FormData();
      data.append('bm_cover_action', 'save');
      data.append('_bm_cover_nonce', app.dataset.nonce || '');
      data.append('artist', cleanText(artistInput.value));
      data.append('song', cleanText(songInput.value));
      data.append('palette', paletteInput.value || 'auto');
      data.append('variation', variationInput.value || '1');
      data.append('post_id', targetInput.value || '0');
      data.append('attach', attachInput.checked ? '1' : '0');
      data.append('replace', replaceInput.checked ? '1' : '0');
      data.append('cover', blob, safeFilename());

      const response = await fetch(app.dataset.endpoint || window.location.href, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
        body: data
      });
      let result;
      try { result = await response.json(); } catch (_) { throw new Error('پاسخ سرور قابل خواندن نیست؛ ورود پنل یا خطای هاست را بررسی کنید.'); }
      if (!response.ok || !result.success) throw new Error(result.message || 'ذخیره‌ی کاور انجام نشد.');

      status.textContent = result.message || 'کاور ذخیره شد.';
      status.className = 'live-status is-success';
      resultLink.replaceChildren();
      const text = document.createElement('span');
      text.textContent = `تصویر رسانه #${result.attachment_id} ذخیره شد`;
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

      if (result.featured && result.post_id) {
        const option = selectedTarget();
        if (option) option.dataset.thumb = String(result.attachment_id);
        refreshAttachmentControls(false);
      }
    } catch (error) {
      status.textContent = error.message || 'ذخیره‌ی کاور انجام نشد.';
      status.className = 'live-status is-error';
    } finally {
      saveButton.disabled = false;
      downloadButton.disabled = false;
    }
  }

  targetInput.addEventListener('change', () => {
    const option = selectedTarget();
    if (option && targetInput.value !== '0') {
      if (option.dataset.artist) artistInput.value = option.dataset.artist;
      if (option.dataset.song) songInput.value = option.dataset.song;
      if (option.dataset.artist || option.dataset.song) {
        artistInput.dispatchEvent(new Event('input', { bubbles: true }));
      }
    }
    refreshAttachmentControls(true);
    scheduleRender();
  });
  [artistInput, songInput, paletteInput, variationInput].forEach(input => {
    input.addEventListener('input', scheduleRender);
    input.addEventListener('change', scheduleRender);
  });
  attachInput.addEventListener('change', () => {
    if (!attachInput.checked) replaceInput.checked = false;
  });
  downloadButton.addEventListener('click', downloadPng);
  form.addEventListener('submit', savePng);

  const font = new FontFace('AhangbanYekan', `url(${JSON.stringify(app.dataset.font || '')})`, { style: 'normal', weight: '400' });
  font.load().then(loaded => {
    document.fonts.add(loaded);
    scheduleRender();
  }).catch(() => scheduleRender());
  refreshAttachmentControls(false);
})();

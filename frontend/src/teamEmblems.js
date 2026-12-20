// Official Formula 1 high-resolution media URLs (2026 season assets on media.formula1.com)

const F1_CDN = 'https://media.formula1.com/image/upload';
const F1_SEASON = '2026';

export function resolveTeamSlug(constructorId = '', name = '') {
  const s = `${constructorId} ${name}`.toLowerCase();
  if (s.includes('mercedes')) return 'mercedes';
  if (s.includes('ferrari')) return 'ferrari';
  if (s.includes('mclaren')) return 'mclaren';
  if (s.includes('aston')) return 'astonmartin';
  if (s.includes('audi') || s.includes('sauber') || s.includes('kick')) return 'audi';
  if (s.includes('alpine')) return 'alpine';
  if (s.includes('williams')) return 'williams';
  if (s.includes('haas')) return 'haasf1team';
  if (s.includes('cadillac')) return 'cadillac';
  if (s.includes('racing_bulls') || s.includes('racing bulls') || s === 'rb' || s.startsWith('rb ') || s.includes('rb f1') || s.includes('visa') || s.includes('alphatauri')) {
    return 'racingbulls';
  }
  if (s.includes('red_bull') || s.includes('red bull')) return 'redbullracing';
  return '';
}

// Monochrome brands use logowhite on dark AMOLED and logoblack on light surfaces so they never blend into the background
const MONOCHROME_SLUGS = new Set(['audi', 'cadillac', 'mercedes', 'williams']);

export function resolveTeamLogoUrl(constructorId = '', name = '', theme = 'dark') {
  const slug = resolveTeamSlug(constructorId, name);
  if (!slug) return null;
  const variant = MONOCHROME_SLUGS.has(slug)
    ? (theme === 'light' ? 'logoblack' : 'logowhite')
    : 'logo';
  return `${F1_CDN}/c_fit,w_400/q_auto/v1740000000/common/f1/${F1_SEASON}/${slug}/${F1_SEASON}${slug}${variant}.webp`;
}

function stripDiacritics(str = '') {
  return String(str)
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .replace(/[^a-zA-Z0-9\s-]/g, '');
}

export function buildF1DriverCode(givenName = '', familyName = '') {
  const g = stripDiacritics(givenName).trim().toLowerCase().replace(/[^a-z]/g, '');
  const f = stripDiacritics(familyName).trim().toLowerCase().replace(/[^a-z]/g, '');
  if (g.length < 3 || f.length < 3) return '';
  return `${g.slice(0, 3)}${f.slice(0, 3)}01`;
}

export function upgradeOpenF1Headshot(url = '') {
  if (!url) return '';
  return String(url)
    .replace('/d_driver_fallback_image.png', '')
    .replace('.transform/1col/image.png', '.transform/4col/image.png');
}

export function resolveDriverPhotoCandidates(drv, openF1Match = null) {
  const urls = [];
  const slug = resolveTeamSlug(drv?.constructorId || '', drv?.teamName || '');
  const code = buildF1DriverCode(drv?.givenName || '', drv?.familyName || '');

  // 1. Official 2026 HD WebP bust portrait (north-cropped from studio cutout at 520x420 Retina HD)
  if (slug && code) {
    urls.push(`${F1_CDN}/c_fill,w_520,h_420,g_north/q_auto/v1740000000/common/f1/${F1_SEASON}/${slug}/${code}/${F1_SEASON}${slug}${code}right.webp`);
  }

  // 2. Upgraded 4col HD PNG from OpenF1 driver record (covers mid-season team swaps like Lawson)
  if (openF1Match?.headshot_url) {
    const hd = upgradeOpenF1Headshot(openF1Match.headshot_url);
    if (hd && !urls.includes(hd)) urls.push(hd);
  }

  return urls;
}

export function normalizeNameAscii(str = '') {
  return stripDiacritics(str).toLowerCase().trim();
}

export function teamMonogram(name = '') {
  const clean = String(name).replace(/F1 Team|Racing|Scuderia/gi, '').trim();
  const words = clean.split(/\s+/).filter(Boolean);
  if (words.length >= 2) return (words[0][0] + words[1][0]).toUpperCase();
  return clean.slice(0, 2).toUpperCase() || 'F1';
}

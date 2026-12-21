(() => {
  'use strict';
  const config = {
    enabled: true,
    start: '2026-12-07T00:00:00+02:00',
    end: '2027-01-15T00:00:00+02:00',
    header: false,
    garland: false,
    logo: false,
    title: false,
    snow: true,
    snowDesktop: 22,
    snowMobile: 10,
    selectors: {
      header: '[data-christmas-header], header',
      logo: '[data-christmas-logo]',
      title: '[data-christmas-title], main h1, h1',
    },
    excluded:
      /(?:^|\/)(?:cart|basket|checkout|order|orders|payment|profile|account|login)(?:\/|$)/i,
  };
  const script = document.currentScript;
  const base = new URL('.', script.src);
  const preview = new URLSearchParams(location.search).get('christmas') === '1';
  if (
    !config.enabled ||
    config.excluded.test(location.pathname) ||
    (!preview &&
      !(
        Date.now() >= Date.parse(config.start) &&
        Date.now() < Date.parse(config.end)
      ))
  )
    return;
  function mount() {
    if (document.documentElement.classList.contains('tp-xmas')) return;
    const css = document.createElement('link');
    css.rel = 'stylesheet';
    css.href = new URL('christmas.css?v=1.4', base).href;
    css.onload = () => {
      document.documentElement.classList.add('tp-xmas');
      const add = (parent, cls) => {
        const e = document.createElement('span');
        e.className = cls;
        e.setAttribute('aria-hidden', 'true');
        parent.append(e);
        return e;
      };
      const anchor = (el, cls) => {
        if (!el) return false;
        if (getComputedStyle(el).position === 'static')
          el.classList.add('tp-xmas-relative');
        el.classList.add(cls);
        return true;
      };
      const header = document.querySelector(config.selectors.header);
      if (
        (config.header || config.garland) &&
        anchor(header, 'tp-xmas-header')
      ) {
        if (config.header) add(header, 'tp-xmas-branches');
        if (config.garland) add(header, 'tp-xmas-garland');
      }
      const logo = document.querySelector(config.selectors.logo);
      if (config.logo && anchor(logo, 'tp-xmas-logo')) add(logo, 'tp-xmas-hat');
      const home = /^\/(?:ua|uk|ru|en)?\/?$/.test(location.pathname);
      const title = document.querySelector(config.selectors.title);
      if (config.title && home && anchor(title, 'tp-xmas-title'))
        add(title, 'tp-xmas-winter');
      if (
        config.snow &&
        !matchMedia('(prefers-reduced-motion: reduce)').matches
      ) {
        const layer = add(document.body, 'tp-xmas-snow');
        const count = matchMedia('(max-width: 767px)').matches
          ? config.snowMobile
          : config.snowDesktop;
        for (let i = 0; i < count; i++) {
          const flake = add(layer, 'tp-xmas-flake');
          flake.textContent = '❄';
          flake.style.cssText = `--x:${Math.random() * 100}%;--size:${
            9 + Math.random() * 11
          }px;--duration:${9 + Math.random() * 11}s;--delay:-${
            Math.random() * 20
          }s;--drift:${Math.random() * 80 - 40}px`;
        }
        document.addEventListener('visibilitychange', () =>
          layer.classList.toggle('tp-xmas-paused', document.hidden)
        );
      }
    };
    document.head.append(css);
  }
  if (document.readyState === 'loading')
    document.addEventListener('DOMContentLoaded', mount, { once: true });
  else mount();
})();

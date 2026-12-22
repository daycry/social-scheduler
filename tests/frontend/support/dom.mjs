import { JSDOM } from 'jsdom';

// Este módulo se importa antes que Vue: Vue guarda la referencia a `document` al cargarse.
const dom = new JSDOM('<!DOCTYPE html><html lang="es"><body></body></html>', { url: 'http://localhost/', pretendToBeVisual: true });
export const { window } = dom;
for (const key of Object.getOwnPropertyNames(window)) {
    if (!(key in globalThis)) Object.defineProperty(globalThis, key, { configurable: true, get: () => window[key], set: value => { window[key] = value; } });
}
// Node ya trae sus propias versiones de estas clases y no valen para los nodos de jsdom.
for (const key of ['window', 'document', 'navigator', 'location', 'history', 'localStorage', 'sessionStorage', 'Event', 'EventTarget', 'CustomEvent', 'File', 'FormData', 'Blob']) {
    Object.defineProperty(globalThis, key, { configurable: true, writable: true, value: key === 'window' ? window : window[key] });
}
window.scrollTo = () => {};
window.matchMedia = globalThis.matchMedia = () => ({ matches: false, addEventListener() {}, removeEventListener() {} });
window.ResizeObserver = globalThis.ResizeObserver = class { observe() {} unobserve() {} disconnect() {} };
window.IntersectionObserver = globalThis.IntersectionObserver = class { observe() {} unobserve() {} disconnect() {} };
window.Element.prototype.scrollIntoView = () => {};
// jsdom no calcula cajas: un elemento conectado y sin `hidden` ni `display: none` cuenta como visible.
window.Element.prototype.getClientRects = function () {
    for (let node = this; node instanceof window.Element; node = node.parentElement) {
        if (node.hidden || node.style?.display === 'none') return [];
    }
    return this.isConnected ? [{}] : [];
};
window.HTMLDialogElement.prototype.showModal = function () { this.setAttribute('open', ''); };
window.HTMLDialogElement.prototype.close = function () { this.removeAttribute('open'); this.dispatchEvent(new window.Event('close')); };

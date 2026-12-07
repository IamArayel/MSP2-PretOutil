// Mesure EcoIndex des pages de Prêt'Outil.
//
// Usage : node docs/tests/ecoindex.mjs https://pretoutil.thecorelab.cloud / /catalogue /catalogue/16 /connexion
//
// Méthode du scraper officiel EcoIndex : Google Chrome sans interface, profil vierge et cache
// désactivé, fenêtre de 1920 x 1080, page chargée puis défilée jusqu'en bas, attente de la fin
// de l'activité réseau. Trois mesures : éléments du DOM (enfants des <svg> exclus), requêtes HTTP,
// taille transférée en Ko. Score calculé avec les quantiles et la formule officiels
// (github.com/cnumr/ecoindex_python_fullstack, components/ecoindex) : DOM pondéré 3, requêtes 2,
// taille 1 ; note A au-dessus de 80, B au-dessus de 70, C au-dessus de 55, etc.
// Node 22 ou plus (WebSocket natif), Google Chrome installé.

import { spawn } from 'node:child_process';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const CHROME = process.env.CHROME ?? '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
const PORT = 9333;

const QUANTILES_DOM = [0, 47, 75, 159, 233, 298, 358, 417, 476, 537, 603, 674, 753, 843, 949, 1076, 1237, 1459, 1801, 2479, 594601];
const QUANTILES_REQUETES = [0, 2, 15, 25, 34, 42, 49, 56, 63, 70, 78, 86, 95, 105, 117, 130, 147, 170, 205, 281, 3920];
const QUANTILES_TAILLE = [0, 1.37, 144.7, 319.53, 479.46, 631.97, 783.38, 937.91, 1098.62, 1265.47, 1448.32, 1648.27, 1876.08, 2142.06, 2465.37, 2866.31, 3401.59, 4155.73, 5400.08, 8037.54, 223212.26];

const pause = (ms) => new Promise((fin) => setTimeout(fin, ms));

function quantile(quantiles, valeur) {
    for (let i = 1; i < quantiles.length; i++) {
        if (valeur < quantiles[i]) {
            return i - 1 + (valeur - quantiles[i - 1]) / (quantiles[i] - quantiles[i - 1]);
        }
    }
    return quantiles.length - 1;
}

function ecoindex(dom, requetes, ko) {
    const score = Math.round(100 - (5 * (3 * quantile(QUANTILES_DOM, dom) + 2 * quantile(QUANTILES_REQUETES, requetes) + quantile(QUANTILES_TAILLE, ko))) / 6);
    const note = score > 80 ? 'A' : score > 70 ? 'B' : score > 55 ? 'C' : score > 40 ? 'D' : score > 25 ? 'E' : score > 10 ? 'F' : 'G';
    return { score, note, ges: +(2 + (2 * (50 - score)) / 100).toFixed(2), eau: +(3 + (3 * (50 - score)) / 100).toFixed(2) };
}

async function mesurer(url) {
    const onglet = await (await fetch(`http://127.0.0.1:${PORT}/json/new?about:blank`, { method: 'PUT' })).json();
    const ws = new WebSocket(onglet.webSocketDebuggerUrl);
    await new Promise((fin) => (ws.onopen = fin));

    let id = 0;
    let charge = false;
    let octets = 0;
    let derniereActivite = Date.now();
    const reponses = new Set();
    const enCours = new Set();
    const attentes = new Map();

    ws.onmessage = ({ data }) => {
        const message = JSON.parse(data);
        if (message.id && attentes.has(message.id)) {
            attentes.get(message.id)(message.result);
            attentes.delete(message.id);
        }
        const requete = message.params?.requestId;
        switch (message.method) {
            case 'Network.requestWillBeSent': enCours.add(requete); derniereActivite = Date.now(); break;
            case 'Network.responseReceived': reponses.add(requete); break;
            case 'Network.loadingFinished': octets += message.params.encodedDataLength; enCours.delete(requete); derniereActivite = Date.now(); break;
            case 'Network.loadingFailed': enCours.delete(requete); derniereActivite = Date.now(); break;
            case 'Page.loadEventFired': charge = true; break;
        }
    };
    const commande = (method, params = {}) => new Promise((fin) => {
        attentes.set(++id, fin);
        ws.send(JSON.stringify({ id, method, params }));
    });

    await commande('Network.enable');
    await commande('Page.enable');
    await commande('Network.setCacheDisabled', { cacheDisabled: true });
    await commande('Emulation.setDeviceMetricsOverride', { width: 1920, height: 1080, deviceScaleFactor: 1, mobile: false });
    await commande('Page.navigate', { url });
    for (let i = 0; i < 300 && !charge; i++) await pause(100);
    await pause(1000);
    await commande('Runtime.evaluate', { expression: 'window.scrollTo(0, document.body.scrollHeight)' });
    await pause(1000);
    // Fin de l'activité réseau : aucune requête en cours depuis 1,5 s (photos chargées à l'approche).
    for (let i = 0; i < 300 && (enCours.size > 0 || Date.now() - derniereActivite < 1500); i++) await pause(100);

    const { result } = await commande('Runtime.evaluate', {
        returnByValue: true,
        expression: `(() => {
            let dansSvg = 0;
            for (const svg of document.getElementsByTagName('svg')) dansSvg += svg.getElementsByTagName('*').length;
            return document.getElementsByTagName('*').length - dansSvg;
        })()`,
    });
    ws.close();
    await fetch(`http://127.0.0.1:${PORT}/json/close/${onglet.id}`);

    const ko = octets / 1000;
    return { url, dom: result.value, requetes: reponses.size, ko: +ko.toFixed(1), ...ecoindex(result.value, reponses.size, ko) };
}

const [base, ...chemins] = process.argv.slice(2);
if (!base || chemins.length === 0) {
    console.error('Usage : node docs/tests/ecoindex.mjs <url de base> <chemin> [<chemin>...]');
    process.exit(1);
}

const profil = mkdtempSync(join(tmpdir(), 'ecoindex-'));
const chrome = spawn(CHROME, ['--headless=new', `--remote-debugging-port=${PORT}`, `--user-data-dir=${profil}`, '--no-first-run', '--no-default-browser-check', 'about:blank'], { stdio: 'ignore' });
try {
    for (let i = 0; i < 50; i++) {
        try { await fetch(`http://127.0.0.1:${PORT}/json/version`); break; } catch { await pause(200); }
    }
    const resultats = [];
    for (const chemin of chemins) resultats.push(await mesurer(new URL(chemin, base).href));
    console.table(resultats);
    const moyenne = Math.round(resultats.reduce((total, r) => total + r.score, 0) / resultats.length);
    console.log(`Moyenne : ${moyenne}/100`);
} finally {
    chrome.kill();
    await pause(500);
    rmSync(profil, { recursive: true, force: true });
}

// Galleries on several sources at once (k6): a page with many maps, the maps behind it
// one by one, and whether anybody gets to see the map of another group.
//
//     php mod/vimigallery/tests/load/sources.php > fixture.json
//     k6 run -e FIXTURE=fixture.json -e DURATION=60s vimigallery-sources.k6.js
import http from 'k6/http';
import exec from 'k6/execution';
import {Counter, Trend} from 'k6/metrics';

const fixture = JSON.parse(open(__ENV.FIXTURE || 'fixture.json'));
const base = __ENV.BASE_URL || fixture.baseurl;
const people = Number(__ENV.VUS || fixture.people.length);
const kinds = ['live', 'stored', 'datafield', 'map'];
const time = {};
const size = {};
for (const kind of kinds) {
    time[kind] = new Trend(`vimigallery_${kind}`, true);
    size[kind] = new Trend(`vimigallery_${kind}_bytes`);
}
const errors = new Counter('vimigallery_errors');
// Something shown that this person may not see.
const leaks = new Counter('vimigallery_leaks');

const limits = {'vimigallery_errors': ['count==0'], 'vimigallery_leaks': ['count==0']};
for (const kind of kinds) {
    limits[`vimigallery_${kind}`] = [`p(95)<${__ENV.MAXMS || 3000}`];
}
export const options = {
    scenarios: {people: {executor: 'constant-vus', vus: people, duration: __ENV.DURATION || '60s'}},
    // One person stays logged in for the whole run.
    noCookiesReset: true,
    thresholds: limits,
};

// Logs in once per virtual user; k6 keeps the cookies.
function login(name) {
    const form = http.get(`${base}/login/index.php`);
    const token = String(form.body).match(/name="logintoken"\s+value="([^"]+)"/);
    const page = http.post(`${base}/login/index.php`, {
        username: name, password: fixture.password, logintoken: token ? token[1] : '',
    });
    if (String(page.body).includes('name="logintoken"')) {
        errors.add(1);
        exec.test.abort(`Login failed: ${name}`);
    }
}

// Opens a page, keeps its time and size, and counts everything that is not a page.
function openPage(kind, url, body = null) {
    const page = body ? http.post(url, body) : http.get(url);
    time[kind].add(page.timings.duration);
    size[kind].add(String(page.body).length);
    if (page.status !== 200 || /class="[^"]*(errorbox|alert-danger)/.test(String(page.body))) {
        errors.add(1);
        console.error(`${kind}: HTTP ${page.status} ${url} ${String(page.body).replace(/\s+/g, ' ').match(/errorbox.{0,200}/) || ''}`);
    }
    return String(page.body);
}

// Fetches one map the way the album does.
function fetchMap(sesskey, cmid, itemid) {
    const answer = http.post(`${base}/lib/ajax/service.php?sesskey=${sesskey}`, JSON.stringify([{
        index: 0, methodname: 'mod_vimigallery_get_item', args: {cmid, itemid: String(itemid)},
    }]), {headers: {'Content-Type': 'application/json'}});
    time.map.add(answer.timings.duration);
    size.map.add(String(answer.body).length);
    return answer.json()[0];
}

let person = null;

export default function () {
    if (!person) {
        person = fixture.people[(exec.vu.idInTest - 1) % fixture.people.length];
        login(person.username);
    }
    for (const kind of ['live', 'stored', 'datafield']) {
        const gallery = fixture.galleries[kind];
        const page = openPage(kind, `${base}/mod/vimigallery/view.php?id=${gallery.cmid}`);
        const slides = (page.match(/class="[^"]*vimigallery-slide[\s"]/g) || []).length;
        const expected = kind === 'datafield' ? gallery.items : person.teacher ? fixture.groups : 1;
        if (slides !== expected) {
            (slides > expected ? leaks : errors).add(1);
            console.error(`${kind}: ${slides} maps instead of ${expected} for ${person.username}`);
        }
        const sesskey = (page.match(/"sesskey":"([^"]+)"/) || [])[1];
        // The maps after the first one are fetched when somebody turns the page.
        const ids = [...page.matchAll(/data-itemid="([^"]+)"/g)].map((match) => match[1]).slice(0, 4);
        for (const id of ids) {
            const map = fetchMap(sesskey, gallery.cmid, id);
            if (map.error || !JSON.parse(map.data.mapjson).nodes.length) {
                errors.add(1);
                console.error(`${kind} ${id}: ${JSON.stringify(map).slice(0, 200)}`);
            }
        }
        // The map of another group, asked for by its number.
        if (kind !== 'datafield' && !person.teacher) {
            const foreign = gallery.ids[(person.group + 1) % gallery.ids.length];
            const map = fetchMap(sesskey, gallery.cmid, foreign);
            if (!map.error) {
                leaks.add(1);
                console.error(`${kind}: ${person.username} got ${foreign}`);
            }
        }
    }
}

// What is kept of a run, for people and for comparing.
export function handleSummary(data) {
    const value = (name, key) => (data.metrics[name] ? Math.round(data.metrics[name].values[key] || 0) : 0);
    const summary = {people, errors: value('vimigallery_errors', 'count'), leaks: value('vimigallery_leaks', 'count'),
        requests: value('http_reqs', 'count'), pages: {}};
    for (const kind of kinds) {
        summary.pages[kind] = {p95ms: value(`vimigallery_${kind}`, 'p(95)'),
            bytes: value(`vimigallery_${kind}_bytes`, 'avg')};
    }
    return {[__ENV.SUMMARY || 'summary.json']: `${JSON.stringify(summary, null, 2)}\n`, stdout: `${JSON.stringify(summary, null, 2)}\n`};
}


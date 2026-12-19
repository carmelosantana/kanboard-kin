// The Kin tools against its pages. Started by mcp.sh.
import assert from 'node:assert/strict';
import {call, checkTools, denied, web} from './mcp-client.mjs';

const read = (as, action, args) => call(as, 'kin_read', action, args);
const write = (as, action, args) => call(as, 'kin_write', action, args);
await checkTools('kin', 'add', {name: 'Rae'});

const {today} = await read('reader', 'list');
const day = days => new Date(Date.parse(today) + days * 86400000).toISOString().slice(0, 10);
const rae = {name: 'Rae & Sam', phone: '555-0101', email: 'rae@example.test', birthday: '1992' + day(5).slice(4), weeks: 2};
const {item} = await write('member', 'add', {...rae, request_key: 'rae'});
const contact_id = item.id;
assert.deepEqual(item, {id: contact_id, ...rae, occasion: '', special_day: '', next_day: today, revision: 1});
assert.deepEqual((await write('member', 'add', {...rae, request_key: 'rae'})).item, item);
const due = await read('reader', 'list', {due: true});
assert.deepEqual([due.account, due.items], ['member', [{id: contact_id, name: rae.name, next_day: today, last_day: null, weeks: 2, due: true}]]);
assert.deepEqual((await read('reader', 'dates')).items, [{day: day(5), contact_id, name: rae.name, label: 'Birthday'}]);

const log = {contact_id, revision: 1, kind: 'Call', note: 'Talked about the hike'};
const logged = await write('member', 'log', log);
assert.deepEqual([logged.item.next_day, logged.item.revision], [day(14), 2]);
assert.deepEqual(await write('member', 'log', log), logged);
assert.match((await write('member', 'log', {...log, note: 'Another'})).error, /changed since/);
assert.deepEqual((await read('reader', 'list', {due: true})).items, []);
const got = await read('reader', 'get', {contact_id});
assert.deepEqual([got.item, got.items], [logged.item, [{day: today, kind: 'Call', note: log.note}]]);
assert.equal((await write('member', 'update', {contact_id, revision: 2, phone: '555-0199'})).item.email, rae.email);
console.log('PASS add once, list due, dates, log once, get and update');

const open = await web('member');
const page = args => open({controller: 'KinController', action: 'index', plugin: 'Kin', ...args});
assert.ok((await page()).includes(rae.name));
const person = await page({contact: contact_id});
assert.ok(person.includes(rae.name) && person.includes(log.note));
console.log('PASS the Kin pages show the contact and the logged call');

for (const as of ['stranger', 'boss']) {
    assert.deepEqual((await read(as, 'list')).items, []);
    assert.deepEqual((await read(as, 'dates')).items, []);
    assert.deepEqual(await read(as, 'get', {contact_id}), denied);
    assert.deepEqual(await write(as, 'update', {contact_id, revision: 3, name: 'Mine'}), denied);
    assert.deepEqual(await write(as, 'log', {contact_id, revision: 3, kind: 'Call'}), denied);
}
for (const [args, message] of [[{name: ' '}, /^name: /], [{name: 'Sam', email: 'oops'}, /^email: /], [{name: 'Sam', occasion: 'Wedding'}, /^special_day: /]]) {
    assert.match((await write('member', 'add', args)).error, message);
}
assert.match((await write('member', 'log', {contact_id, revision: 3, kind: 'Call', day: day(1)})).error, /^day: /);
assert.equal((await read('member', 'list')).items.length, 1);
console.log('PASS a stranger and an app admin are denied, bad values are refused');

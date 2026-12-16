const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');

const blade = readFileSync(join(__dirname, '../../resources/views/layouts/partials/header.blade.php'), 'utf8');
const source = blade.slice(blade.indexOf('                function escapeHtml('), blade.indexOf('                function showPortalToast('));

test('notification center combines independent unread counters and clears badge', () => {
    const badge = { style: {}, textContent: '' };
    const subtitle = {};
    const routines = new Function('badge', 'button', 'subtitle', 'list', 'attendanceList', source + '\nreturn { updateBadge };')(badge, null, subtitle, {}, {});
    routines.updateBadge(2, 3);
    assert.equal(badge.textContent, '5');
    assert.equal(badge.style.display, '');
    assert.match(subtitle.textContent, /3 mensagens/);
    routines.updateBadge(0, 100);
    assert.equal(badge.textContent, '99+');
    routines.updateBadge(0, 0);
    assert.equal(badge.style.display, 'none');
});

test('attendance inbox is rendered separately from portal history and escapes names', () => {
    const list = {}, attendanceList = {};
    const routines = new Function('badge', 'button', 'subtitle', 'list', 'attendanceList', source + '\nreturn { updateList, updateAttendanceList };')(null, null, null, list, attendanceList);
    routines.updateList([{ url: '/notifications/1/open', title: 'Aviso interno' }]);
    routines.updateAttendanceList([{ url: '/conversations/3', title: '<Contato>', message: '2 mensagens não lidas' }]);
    assert.match(list.innerHTML, /Aviso interno/);
    assert.match(attendanceList.innerHTML, /\/conversations\/3/);
    assert.match(attendanceList.innerHTML, /&lt;Contato&gt;/);
    assert.doesNotMatch(attendanceList.innerHTML, /<Contato>/);
    routines.updateAttendanceList([]);
    assert.match(attendanceList.innerHTML, /Nenhuma mensagem não lida/);
    assert.match(list.innerHTML, /Aviso interno/);
});

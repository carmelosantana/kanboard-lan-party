import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const checker = fileURLToPath(new URL('../../tools/pilot/check-evidence.mjs', import.meta.url));
const sha = 'a'.repeat(40);

// Synthetic observations only. Never write a fixture to the pilot capture path.
const idle = { peerConnections: 0, candidateGatherings: 0, negotiations: 0, signalingSends: 0 };
const blocked = { ...idle, left: 1, seatReleased: 1 };
const invitationRemoval = {
  activityVisible: 0, pendingAB: 0, pendingBA: 0, newInvites: 0,
  refriended: 1, revivedInvites: 0, completedResultsPreserved: 1,
};
const common = {
  'cold-start': {
    independentHttpsHosts: 2, separateNetworks: 2, pairedPeers: 0, approvals: 1,
    gamesVisible: 0, mutualApproval: 1, differentLaunchUrls: 1, approvedGameVisible: 1,
    privateGamesVisible: 0, mismatchedJoin: 0, localPlay: 1,
  },
  identity: {
    signIns: 2, linked: 1, peerOffline: 1, unlinked: 1, localAccess: 0, reconnected: 1,
    revocationDelivered: 1, freshSignIns: 2, relinked: 1, historyPreserved: 1,
  },
  saves: {
    readsBeforeOptIn: 0, optedIn: 1, continuedOnB: 1, offlineEditB: 1, changedA: 1,
    conflict: 1, cancelled: 1, draftsRetained: 2, chosenCopyApplied: 1,
  },
  rankings: {
    verifiedA: 900, serverReportedB: 1000, linkedPlayerRows: 2, retryAddedRows: 0,
    browserExports: 0, wrongRulesetBadges: 0,
  },
  friends: {
    sameHostNonfriendViews: 0, mutualFriends: 1, optedIn: 1, activityVisible: 1,
    refreshStopped: 1, expiredWithin60s: 1, staleJoin: 0, appearOffline: 1, offlineViews: 0,
  },
  'offline-invite': { queuedOffline: 1, deliveredWhileValid: 1 },
  'room-close': { pendingInvite: 1, roomClosed: 1, remainingInvites: 0 },
  'challenge-deadline': { pendingChallenge: 1, deadlineReached: 1, remainingChallenges: 0 },
  block: { invitedAB: 1, invitedBA: 1, blocked: 1, ...invitationRemoval },
  unfriend: { invitedAB: 1, invitedBA: 1, unfriended: 1, ...invitationRemoval },
  seats: {
    lastSeatContenders: 2, admitted: 1, retryExtraSeats: 0, abandoned: 1, seatReleased: 1,
    reservedAgain: 1, expired: 1, lateConfirmationsAccepted: 0, nextPlayerAdmitted: 1,
  },
  'seat-decline': { reserved: 1, declined: 1, seatReleased: 1 },
  'revoke-a': { revokedByA: 1, remoteRequestsAllowed: 0, localPlay: 1, historyPreserved: 1 },
  'revoke-b': { revokedByB: 1, remoteRequestsAllowed: 0, localPlay: 1, historyPreserved: 1 },
};
const server = {
  'server-play': { webRtcEnabled: 0, joined: 1, confirmed: 1, backendTurn: 1, finished: 1, ...idle },
};
const prompt = { freshAttempt: 1, admitted: 2, disclosures: 2, accepted: 1 };
const direct = {
  refusal: { ...prompt, declined: 1, ...blocked },
  unanswered: { ...prompt, timedOut: 1, ...blocked },
  withdrawal: { ...prompt, withdrawn: 1, ...blocked },
  'direct-play': {
    ...prompt, ...idle, secondAccepted: 1, authorized: 1, peerConnectionsAfter: 2,
    candidateGatheringsAfter: 2, negotiationsAfter: 1, signalingSendsAfter: 4,
    directConnected: 1, gameAction: 1, finished: 1, peerOnlyExports: 0, backendVerified: 1,
  },
  'roster-change': { priorConsents: 2, rosterChanged: 1, reusedConsents: 0, ...idle, freshPrompts: 2 },
};

function matrix() {
  const records = [];
  for (const [game, specific] of [['turn-race', server], ['direct-race', direct]]) {
    for (const host of ['A', 'B']) {
      for (const [name, observations] of Object.entries({ ...common, ...specific })) {
        records.push({
          run_id: 'b'.repeat(32), sha, game, gameVersion: '1.0.0', protocolVersion: 1,
          browserA: ['firefox', 140, 1], browserB: ['chrome', 141, 0, 1234, 56],
          host, case: name, central: { hostedAccounts: 0, planetBeige: 0, kanworks: 0, directories: 0 },
          events: Object.entries(observations), result: 'pass',
        });
      }
    }
  }
  return records;
}

function capture(t, data) {
  const dir = mkdtempSync(join(tmpdir(), 'lanparty-synthetic-'));
  t.after(() => rmSync(dir, { recursive: true }));
  const file = join(dir, 'synthetic.json');
  writeFileSync(file, typeof data === 'string' ? data : JSON.stringify(data));
  return file;
}

function check(file, expected = sha) {
  const { status, stdout, stderr } = spawnSync(process.execPath, [checker, file, expected], { encoding: 'utf8' });
  return { status, stdout, stderr };
}

test('the complete synthetic matrix passes twice without changing the evidence', t => {
  const file = capture(t, matrix());
  const original = readFileSync(file, 'utf8');
  const first = check(file);
  assert.deepEqual(first, { status: 0, stdout: 'PASS 68 cases\n', stderr: '' });
  assert.deepEqual(check(file), first);
  assert.equal(readFileSync(file, 'utf8'), original);
});

function rejects(t, data, expected) {
  assert.deepEqual(check(capture(t, data), expected), {
    status: 1, stdout: '', stderr: 'FAIL invalid pilot evidence\n',
  });
}

for (const [name, change] of Object.entries({
  'no B host': rows => rows.filter(row => row.host !== 'B'),
  'server only': rows => rows.filter(row => row.game !== 'direct-race'),
  'no unanswered prompt': rows => rows.filter(row => row.case !== 'unanswered'),
  'missing one common observation on direct B': rows =>
    rows.filter(row => !(row.host === 'B' && row.game === 'direct-race' && row.case === 'unfriend')),
  'extra duplicate': rows => [...rows, rows[0]],
  'duplicate replacing a case': rows => [rows[1], ...rows.slice(1)],
  'foreign role': rows => [{ ...rows[0], host: 'C' }, ...rows.slice(1)],
  'foreign game': rows => [{ ...rows[0], game: 'other' }, ...rows.slice(1)],
  'transport on wrong game': rows => [{ ...rows[0], case: 'direct-play' }, ...rows.slice(1)],
})) {
  test(`exact matrix required, reject ${name}`, t => rejects(t, change(matrix())));
}

test('reject a truncated file without echoing parser input', t => {
  rejects(t, JSON.stringify(matrix()).slice(0, -2) + 'PRIVATE');
});

test('reject a complete run captured against an older commit', t => {
  rejects(t, matrix(), 'c'.repeat(40));
});

for (const [name, patch] of Object.entries({
  'mixed concurrent runs': { run_id: 'd'.repeat(32) },
  'mixed commits': { sha: 'c'.repeat(40) },
  'missing game version': { gameVersion: undefined },
  'mixed game versions': { gameVersion: '1.0.1' },
  'mixed protocol versions': { protocolVersion: 2 },
  'mixed browser versions': { browserA: ['firefox', 141, 0] },
  'missing browser B': { browserB: undefined },
  'failed case': { result: 'fail' },
  'unexpected field': { player: 'PRIVATE' },
  'unexpected central field': { central: { ...matrix()[0].central, details: 'PRIVATE' } },
  'central dependency': { central: { ...matrix()[0].central, hostedAccounts: 1 } },
  'missing offline check': { central: { hostedAccounts: 0 } },
})) {
  test(`reject a record with ${name}`, t => {
    const rows = matrix();
    Object.assign(rows.at(-1), patch);
    rejects(t, rows);
  });
}

for (const [name, patch] of Object.entries({
  'free text run ID': { run_id: 'PRIVATE' },
  'address as game version': { gameVersion: '192.0.2.1' },
  'unversioned protocol': { protocolVersion: 0 },
  'free text browser': { browserB: ['PRIVATE', 1] },
  'browser missing version': { browserA: ['firefox'] },
  'free text version': { browserA: ['firefox', 'PRIVATE'] },
})) {
  test(`reject invalid metadata throughout run, ${name}`, t => {
    rejects(t, matrix().map(row => ({ ...row, ...patch })));
  });
}

function eventsFor(rows, name) {
  return rows.find(row => row.case === name).events;
}

for (const [name, label, count] of [
  ['cold-start', 'privateGamesVisible', 1],
  ['identity', 'freshSignIns', 1],
  ['saves', 'draftsRetained', 1],
  ['rankings', 'verifiedA', 1000],
  ['friends', 'expiredWithin60s', 0],
  ['offline-invite', 'deliveredWhileValid', 0],
  ['room-close', 'remainingInvites', 1],
  ['challenge-deadline', 'remainingChallenges', 1],
  ['block', 'pendingAB', 1],
  ['unfriend', 'revivedInvites', 1],
  ['seats', 'admitted', 2],
  ['seat-decline', 'seatReleased', 0],
  ['revoke-a', 'remoteRequestsAllowed', 1],
  ['revoke-b', 'historyPreserved', 0],
  ['server-play', 'webRtcEnabled', 1],
  ['server-play', 'peerConnections', 1],
  ['refusal', 'declined', 0],
  ['refusal', 'negotiations', 1],
  ['refusal', 'seatReleased', 0],
  ['unanswered', 'signalingSends', 1],
  ['withdrawal', 'peerConnections', 1],
  ['direct-play', 'candidateGatherings', 1],
  ['direct-play', 'negotiationsAfter', 0],
  ['direct-play', 'signalingSendsAfter', 1.5],
  ['direct-play', 'peerOnlyExports', 1],
  ['direct-play', 'backendVerified', 0],
  ['roster-change', 'reusedConsents', 1],
  ['roster-change', 'candidateGatherings', 1],
]) {
  test(`pass flag cannot override ${name} ${label}=${count}`, t => {
    const rows = matrix();
    eventsFor(rows, name).find(([key]) => key === label)[1] = count;
    rejects(t, rows);
  });
}

for (const [name, mutate] of Object.entries({
  'missing event': events => events.pop(),
  'duplicate event': events => events.push(events[0]),
  'unknown event': events => events.push(['PRIVATE', 1]),
  'extra event detail': events => events[0].push('PRIVATE'),
  'string count': events => { events[0][1] = '1'; },
  'boolean count': events => { events[0][1] = true; },
  'release before decline': events => events.splice(4, 0, events.pop()),
})) {
  test(`reject refusal with ${name}`, t => {
    const rows = matrix();
    mutate(eventsFor(rows, 'refusal'));
    rejects(t, rows);
  });
}

test('reject candidate gathering moved before the second consent even with correct totals', t => {
  const rows = matrix();
  const events = eventsFor(rows, 'direct-play');
  const index = key => events.findIndex(([name]) => name === key);
  const [candidate] = events.splice(index('candidateGatheringsAfter'), 1);
  events.splice(index('secondAccepted'), 0, candidate);
  rejects(t, rows);
});

test('duplicate JSON keys cannot hide a failure or a central dependency', t => {
  const source = JSON.stringify(matrix());
  rejects(t, source.replace('"result":', '"result":"fail","result":'));
  rejects(t, source.replace('"kanworks":', '"kanworks":1,"kanworks":'));
});

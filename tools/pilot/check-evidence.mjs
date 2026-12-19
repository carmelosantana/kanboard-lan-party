import { readFileSync } from 'node:fs';
import { isDeepStrictEqual } from 'node:util';

function requireEvidence(condition) {
  if (!condition) throw new Error('Invalid pilot evidence');
}

// Ordered [label, count] checkpoints for each case. Counts cover the whole
// attempt unless split at unanimous authorization in direct-play.
const common = {
  'cold-start': [
    ['independentHttpsHosts', 2], ['separateNetworks', 2], ['pairedPeers', 0], ['approvals', 1],
    ['gamesVisible', 0], ['mutualApproval', 1], ['differentLaunchUrls', 1], ['approvedGameVisible', 1],
    ['privateGamesVisible', 0], ['mismatchedJoin', 0], ['localPlay', 1],
  ],
  identity: [
    ['signIns', 2], ['linked', 1], ['peerOffline', 1], ['unlinked', 1], ['localAccess', 0],
    ['reconnected', 1], ['revocationDelivered', 1], ['freshSignIns', 2], ['relinked', 1],
    ['historyPreserved', 1],
  ],
  saves: [
    ['readsBeforeOptIn', 0], ['optedIn', 1], ['continuedOnB', 1], ['offlineEditB', 1],
    ['changedA', 1], ['conflict', 1], ['cancelled', 1], ['draftsRetained', 2], ['chosenCopyApplied', 1],
  ],
  rankings: [
    ['verifiedA', 900], ['serverReportedB', 1000], ['linkedPlayerRows', 2],
    ['retryAddedRows', 0], ['browserExports', 0], ['wrongRulesetBadges', 0],
  ],
  friends: [
    ['sameHostNonfriendViews', 0], ['mutualFriends', 1], ['optedIn', 1], ['activityVisible', 1],
    ['refreshStopped', 1], ['expiredWithin60s', 1], ['staleJoin', 0], ['appearOffline', 1], ['offlineViews', 0],
  ],
  'offline-invite': [['queuedOffline', 1], ['deliveredWhileValid', 1]],
  'room-close': [['pendingInvite', 1], ['roomClosed', 1], ['remainingInvites', 0]],
  'challenge-deadline': [['pendingChallenge', 1], ['deadlineReached', 1], ['remainingChallenges', 0]],
  block: removal('blocked'),
  unfriend: removal('unfriended'),
  seats: [
    ['lastSeatContenders', 2], ['admitted', 1], ['retryExtraSeats', 0], ['abandoned', 1],
    ['seatReleased', 1], ['reservedAgain', 1], ['expired', 1], ['lateConfirmationsAccepted', 0],
    ['nextPlayerAdmitted', 1],
  ],
  'seat-decline': [['reserved', 1], ['declined', 1], ['seatReleased', 1]],
  'revoke-a': [['revokedByA', 1], ['remoteRequestsAllowed', 0], ['localPlay', 1], ['historyPreserved', 1]],
  'revoke-b': [['revokedByB', 1], ['remoteRequestsAllowed', 0], ['localPlay', 1], ['historyPreserved', 1]],
};

function removal(action) {
  return [
    ['invitedAB', 1], ['invitedBA', 1], [action, 1], ['activityVisible', 0], ['pendingAB', 0],
    ['pendingBA', 0], ['newInvites', 0], ['refriended', 1], ['revivedInvites', 0], ['completedResultsPreserved', 1],
  ];
}

const idle = [['peerConnections', 0], ['candidateGatherings', 0], ['negotiations', 0], ['signalingSends', 0]];
const prompt = [['freshAttempt', 1], ['admitted', 2], ['disclosures', 2], ['accepted', 1]];
const blocked = [...idle, ['left', 1], ['seatReleased', 1]];
const positive = count => Number.isSafeInteger(count) && count > 0;
const games = {
  'turn-race': {
    'server-play': [
      ['webRtcEnabled', 0], ['joined', 1], ['confirmed', 1], ['backendTurn', 1], ['finished', 1], ...idle,
    ],
  },
  'direct-race': {
    refusal: [...prompt, ['declined', 1], ...blocked],
    unanswered: [...prompt, ['timedOut', 1], ...blocked],
    withdrawal: [...prompt, ['withdrawn', 1], ...blocked],
    'direct-play': [
      ...prompt, ...idle, ['secondAccepted', 1], ['authorized', 1],
      ['peerConnectionsAfter', positive], ['candidateGatheringsAfter', positive],
      ['negotiationsAfter', positive], ['signalingSendsAfter', positive],
      ['directConnected', 1], ['gameAction', 1], ['finished', 1], ['peerOnlyExports', 0], ['backendVerified', 1],
    ],
    'roster-change': [
      ['priorConsents', 2], ['rosterChanged', 1], ['reusedConsents', 0], ...idle, ['freshPrompts', 2],
    ],
  },
};

function checkEvents(events, required) {
  requireEvidence(Array.isArray(events) && events.length === required.length);
  for (const [index, [label, count]] of required.entries()) {
    const event = events[index];
    requireEvidence(Array.isArray(event) && event.length === 2 && event[0] === label);
    requireEvidence(count === positive ? positive(event[1]) : event[1] === count);
  }
}

const fields = [
  'run_id', 'sha', 'game', 'gameVersion', 'protocolVersion', 'browserA', 'browserB',
  'host', 'case', 'central', 'events', 'result',
];
const offline = { hostedAccounts: 0, planetBeige: 0, kanworks: 0, directories: 0 };

function browser(value) {
  return Array.isArray(value) && value.length >= 2 && value.length <= 5
    && ['chrome', 'chromium', 'edge', 'firefox', 'safari'].includes(value[0])
    && value[1] > 0 && value.slice(1).every(n => Number.isSafeInteger(n) && n >= 0);
}

function validate(records, expected) {
  requireEvidence(Array.isArray(records));
  const remaining = new Map();
  for (const [game, specific] of Object.entries(games)) {
    for (const host of ['A', 'B']) {
      for (const [name, events] of Object.entries({ ...common, ...specific })) {
        remaining.set(JSON.stringify([game, host, name]), events);
      }
    }
  }

  const versions = new Map();
  const first = records[0];
  for (const row of records) {
    requireEvidence(Object.keys(row).length === fields.length && fields.every(k => Object.hasOwn(row, k)));
    requireEvidence(typeof row.run_id === 'string' && /^[0-9a-f]{32}$/.test(row.run_id)
      && row.run_id === first.run_id && row.sha === expected && row.result === 'pass');
    requireEvidence(isDeepStrictEqual(row.central, offline));
    requireEvidence(browser(row.browserA) && browser(row.browserB)
      && isDeepStrictEqual(row.browserA, first.browserA) && isDeepStrictEqual(row.browserB, first.browserB));
    requireEvidence(typeof row.gameVersion === 'string' && /^\d+\.\d+\.\d+$/.test(row.gameVersion)
      && Number.isSafeInteger(row.protocolVersion) && row.protocolVersion > 0);
    const version = [row.gameVersion, row.protocolVersion];
    if (!versions.has(row.game)) versions.set(row.game, version);
    requireEvidence(isDeepStrictEqual(versions.get(row.game), version));

    const key = JSON.stringify([row.game, row.host, row.case]);
    requireEvidence(remaining.has(key));
    checkEvents(row.events, remaining.get(key));
    remaining.delete(key);
  }
  requireEvidence(remaining.size === 0);
}

try {
  const [file, expected] = process.argv.slice(2);
  requireEvidence(process.argv.length === 4 && /^[0-9a-f]{40}$/.test(expected));
  const source = readFileSync(file, 'utf8');
  const records = JSON.parse(source);
  validate(records, expected);
  // JSON.parse keeps only the last value of duplicate keys. Every valid row
  // has exactly two objects and no allowed string contains a colon.
  const keysPerRow = fields.length + Object.keys(offline).length;
  requireEvidence(source.match(/:/g).length === records.length * keysPerRow);
  console.log(`PASS ${records.length} cases`);
} catch {
  // Parser and filesystem errors may contain evidence or private paths.
  console.error('FAIL invalid pilot evidence');
  process.exitCode = 1;
}

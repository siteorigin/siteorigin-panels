import assert from 'node:assert/strict';
import { test } from 'node:test';
import { unzipSync } from 'fflate';
import { releaseZip } from '../tools/release-zip.mjs';

const original = { 'plugin/file.php': Buffer.from('<?php return 1;') };
const changed = { 'plugin/file.php': Buffer.from('<?php return 2;') };

function stamp(zip) {
	let date;
	unzipSync(zip, {
		filter(entry) {
			date = entry.mtime;
			return false;
		},
	});
	assert.ok(date instanceof Date);
	return date.getTime();
}

test('Rebuilding unchanged sources is stable but replacing PHP changes the extracted timestamp', () => {
	const epoch = process.env.SOURCE_DATE_EPOCH;
	try {
		delete process.env.SOURCE_DATE_EPOCH;
		const before = releaseZip(original);
		const after = releaseZip(changed);
		assert.deepEqual(releaseZip(original), before);
		assert.notEqual(stamp(before), stamp(after));
		assert.deepEqual(
			Buffer.from(unzipSync(after)['plugin/file.php']),
			changed['plugin/file.php'],
		);
	} finally {
		if (epoch === undefined) delete process.env.SOURCE_DATE_EPOCH;
		else process.env.SOURCE_DATE_EPOCH = epoch;
	}
});

test('Release times are UTC and reproducible even inside a local daylight saving gap', () => {
	const zone = process.env.TZ;
	try {
		const instant = Date.UTC(2026, 2, 8, 2, 15, 37);
		const epoch = String(instant / 1000);
		process.env.TZ = 'America/New_York';
		const archived = releaseZip(original, epoch);
		assert.equal(process.env.TZ, 'America/New_York');
		process.env.TZ = 'UTC';
		assert.deepEqual(releaseZip(original, epoch), archived);
		assert.equal(stamp(archived), instant - 1000);
		for (const invalid of ['', '2e9', '0', '-1', '4102444800']) {
			assert.throws(() => releaseZip(original, invalid));
		}
	} finally {
		if (zone === undefined) delete process.env.TZ;
		else process.env.TZ = zone;
	}
});

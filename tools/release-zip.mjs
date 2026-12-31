import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { zipSync } from 'fflate';

// A ZIP stores local calendar fields, rounded down to two seconds. Extractors
// can preserve them, so a constant across releases can leave stale OPcache
// entries even with timestamp validation enabled.
function modified(files, epoch) {
	if (epoch !== undefined) {
		assert.match(epoch, /^\d+$/, 'SOURCE_DATE_EPOCH must contain whole Unix seconds');
		const time = Number(epoch) * 1000;
		assert(
			time >= Date.UTC(1980, 0, 1) && time < Date.UTC(2100, 0, 1),
			'ZIP years must be 1980–2099',
		);
		return time;
	}

	// Standalone source trees may have neither Git history nor a release date.
	// Assign the entire build a stable timestamp from its actual payload.
	const digest = createHash('sha256');
	for (const name of Object.keys(files).sort()) {
		const bytes = files[name];
		digest
			.update(name)
			.update('\0' + bytes.length + '\0')
			.update(bytes);
	}
	const start = Date.UTC(2000, 0, 1);
	const slots = (Date.UTC(2026, 0, 1) - start) / 2000;
	return start + (digest.digest().readUIntBE(0, 6) % slots) * 2000;
}

export function releaseZip(files, epoch = process.env.SOURCE_DATE_EPOCH) {
	const mtime = modified(files, epoch);
	const zone = process.env.TZ;
	try {
		// fflate uses local date getters. A DST transition in the build
		// machine's zone must not affect either copy of the ZIP header.
		process.env.TZ = 'UTC';
		return zipSync(files, { level: 9, mtime });
	} finally {
		if (zone === undefined) delete process.env.TZ;
		else process.env.TZ = zone;
	}
}

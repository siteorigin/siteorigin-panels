import assert from 'node:assert/strict';
import { chromium, firefox, webkit } from 'playwright';

export const engine = [chromium, firefox, webkit].find(
	(candidate) => candidate.name() === (process.env.WP_BROWSER || 'chromium'),
);
assert.ok(engine, 'WP_BROWSER must be chromium, firefox or webkit');

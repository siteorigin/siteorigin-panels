import { PNG } from 'pngjs';
import { mkdirSync, writeFileSync } from 'node:fs';

// Theme templates can refer directly to these historical PNG paths.
// Generate fresh marks at their original intrinsic size.
const inks = {
	black: 0x17191e,
	blue: 0x176da7,
	charcoal: 0x393d44,
	green: 0x297944,
	light: 0xf5f5f5,
	orange: 0xb54113,
	pink: 0xb33073,
	purple: 0x693da4,
	slate: 0x50647d,
	turquoise: 0x067772,
	tirquoise: 0x067772,
};

function write(folder, name, width, height, pixel) {
	const directory = 'widgets/img/' + folder;
	mkdirSync(directory, { recursive: true });
	const image = new PNG({ width, height });
	for (let y = 0; y < height; y++) {
		for (let x = 0; x < width; x++) image.data.set(pixel(x, y), 4 * (width * y + x));
	}
	writeFileSync(directory + '/' + name + '.png', PNG.sync.write(image));
}

function onStroke(x, y, ax, ay, dx, dy) {
	const length = (x - ax) * dx + (y - ay) * dy;
	const distance = Math.min(1, Math.max(0, length / (dx * dx + dy * dy)));
	return Math.hypot(x - ax - dx * distance, y - ay - dy * distance) < 1.22;
}

for (const [name, color] of Object.entries(inks)) {
	write('checks', name, 14, 11, (x, y) => {
		let samples = 0;
		for (let sx = x + 0.0625; sx < x + 1; sx += 0.125) {
			for (let sy = y + 0.0625; sy < y + 1; sy += 0.125) {
				if (
					onStroke(sx, sy, 1.35, 5.8, 3.8, 3.65) ||
					onStroke(sx, sy, 5.15, 9.45, 7.5, -8.1)
				)
					samples++;
			}
		}
		return [color >> 16, (color >> 8) & 255, color & 255, Math.round((samples * 255) / 64)];
	});
}
for (const [name, base] of [
	['light', 247],
	['dark', 51],
]) {
	write('textures', name + '-dashed', 72, 72, (x, y) => {
		const pattern = (x + y) % 6 === 0 && (x + 5 * y) % 12 < 6;
		const shade = base + (pattern ? (base > 127 ? -9 : 9) : 0);
		return [shade, shade, shade, 255];
	});
}

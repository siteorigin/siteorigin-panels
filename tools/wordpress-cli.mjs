import { execFileSync } from 'node:child_process';

export function wpCli(...command) {
	const phar = process.env.WP_CLI_PHAR;
	const prefix = phar ? ['-d', 'memory_limit=512M', phar] : [];
	execFileSync(phar ? 'php' : 'wp', [...prefix, ...command, '--no-color'], { stdio: 'inherit' });
}

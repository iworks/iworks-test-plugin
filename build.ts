/**
 * Release build for iWorks Test Plugin.
 *
 * Generates versioned release zips:
 *   release/iworks-test-plugin.<version>.zip  (contains iworks-test-plugin/ folder)
 *
 * Per version:
 *   - replaces the plugin version in the main file and readme.txt
 *   - replaces the dev update URL (https://wordpress.test/) with the
 *     production URL (https://premium.iworks.pl)
 *   - generates index.php guards ("Silence is golden") in every directory
 *   - verifies no development files leaked into the stage, then zips
 *
 * Run: bun run build.ts
 */
import * as fs from "node:fs";
import * as path from "node:path";
import { createRequire } from "node:module";
const archiver = createRequire(import.meta.url)("archiver");

const ROOT = import.meta.dir;
const SLUG = "iworks-test-plugin";
const DEV_URL = "https://wordpress.test/";
const PROD_URL = "https://premium.iworks.pl";
const RELEASE_DIR = path.join(ROOT, "release");
const DIST_DIR = path.join(ROOT, "dist");

/** Versions to build: 1.0.0 → 5.1.1, mixed patch/minor/major bumps. */
const VERSIONS = [
	"1.0.0", "1.0.1", "1.1.0", "1.2.0", "1.2.1",
	"2.0.0", "2.1.0", "2.1.1", "3.0.0", "3.0.1",
	"3.1.0", "3.2.0", "3.2.1", "4.0.0", "4.0.1",
	"4.1.0", "4.1.1", "5.0.0", "5.0.1", "5.1.1",
];

/** Files shipped in the release. */
const SHIPPED = ["iworks-test-plugin.php", "readme.txt", "uninstall.php"];
const SHIPPED_DIRS = ["inc"];

/** Never allowed in a release — build fails if any path matches. */
const BANNED = [
	/(^|\/)\.git(\/|$)/, /node_modules\//, /(^|\/)package\.json$/,
	/(^|\/)(bun|package)-lock/, /(^|\/)\.gitignore$/, /\.md$/i,
	/(^|\/)(build|gruntfile|webpack\.config|vite\.config)\.[jt]s$/i,
	/(^|\/)(tests?|src)\//, /\.(test|spec)\.[jt]s$/i,
	/(^|\/)(phpcs\.xml.*|phpstan\.neon.*|phpunit\.xml.*|\.env.*)$/i,
	/(^|\/)(plugin-check\.log|[^\/]*\.log)$/i,
	/(^|\/)(AGENTS|CLAUDE|GEMINI|copilot-instructions)\.md$/i,
	/(^|\/)\.(cursor|cursorrules|aider[^\/]*|opencode[^\/]*|windsurfrules|playwright-mcp)/i,
	/(^|\/)(mcp\.json|llms(-full)?\.txt|prompts?\/)/i,
	/(^|\/)release\//, /(^|\/)dist\//,
];

function walk(dir: string): string[] {
	return fs
		.readdirSync(dir, { withFileTypes: true })
		.flatMap((e) => {
			const p = path.join(dir, e.name);
			return e.isDirectory() ? walk(p) : [p];
		});
}

function verifyStage(stage: string) {
	for (const file of walk(stage)) {
		const rel = path.relative(stage, file);
		for (const re of BANNED) {
			if (re.test(rel)) throw new Error(`Banned file in release: ${rel}`);
		}
	}
}

/** Recursively add index.php guards ("Silence is golden"). */
function addIndexGuards(dir: string) {
	for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
		if (!entry.isDirectory()) continue;
		const guard = path.join(dir, entry.name, "index.php");
		fs.writeFileSync(guard, "<?php\n// Silence is golden.\n");
		addIndexGuards(path.join(dir, entry.name));
	}
}

function zipDirectory(source: string, out: string): Promise<void> {
	return new Promise((resolve, reject) => {
		const output = fs.createWriteStream(out);
		const archive = new archiver.ZipArchive({ zlib: { level: 9 } });
		output.on("close", () => resolve());
		archive.on("error", reject);
		archive.pipe(output);
		archive.directory(source, SLUG);
		archive.finalize();
	});
}

for (const version of VERSIONS) {
	const stage = path.join(RELEASE_DIR, version, SLUG);
	fs.rmSync(path.join(RELEASE_DIR, version), { recursive: true, force: true });
	fs.mkdirSync(stage, { recursive: true });

	// Copy shipped files.
	for (const file of SHIPPED) fs.copyFileSync(path.join(ROOT, file), path.join(stage, file));
	for (const dir of SHIPPED_DIRS) {
		fs.cpSync(path.join(ROOT, dir), path.join(stage, dir), { recursive: true });
	}

	// Replace version + production URL in every shipped text file.
	for (const file of walk(stage)) {
		if (!/\.(php|txt)$/.test(file)) continue;
		let content = fs.readFileSync(file, "utf8");
		content = content
			.replaceAll("IWORKS_TEST_PLUGIN_VERSION', '1.0.0'", `IWORKS_TEST_PLUGIN_VERSION', '${version}'`)
			.replace(/^ \* Version:\s+1\.0\.0$/m, ` * Version:           ${version}`)
			.replace(/^Stable tag: 1\.0\.0$/m, `Stable tag: ${version}`)
			.replaceAll(DEV_URL, PROD_URL);
		fs.writeFileSync(file, content);
	}

	// Index guards, verify, zip.
	addIndexGuards(stage);
	verifyStage(stage);

	const zipPath = path.join(DIST_DIR, `${SLUG}.${version}.zip`);
	fs.mkdirSync(DIST_DIR, { recursive: true });
	await zipDirectory(stage, zipPath);

	// Sanity: the shipped plugin must carry the production URL and its version.
	const main = fs.readFileSync(path.join(stage, "iworks-test-plugin.php"), "utf8");
	if (!main.includes(PROD_URL) || main.includes(DEV_URL)) {
		throw new Error(`[${version}] URL replacement failed`);
	}
	if (!main.includes(`'${version}'`)) {
		throw new Error(`[${version}] version replacement failed`);
	}
	console.log(`OK ${SLUG}.${version}.zip (${zipPath})`);
}
console.log("Done.");

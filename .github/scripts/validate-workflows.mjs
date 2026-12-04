#!/usr/bin/env node
/**
 * Kiem tra workflow GitHub Actions: bat loi "thut lech" (misindent).
 *
 * Bug kinh dien: mot key trong khoi `with:` bi thut lui 2 khoang => no tro thanh
 * key cua step. GitHub Actions bao loi
 *   "This run likely failed because of a workflow file issue"
 * ma khong chi ra chi tiet, rat kho do.
 *
 * Script nay doc truc tiep file (khong can thu vien ngoai) va so san moi step
 * voi danh sach key hop le, kiem tra key nao "roi" ra ngoai khoi `with:`.
 *
 * Chay:  node .github/scripts/validate-workflows.mjs
 */
import { readFileSync, readdirSync } from "node:fs";
import { resolve, dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const root = resolve(dirname(fileURLToPath(import.meta.url)), "..", "..");
const workflowsDir = resolve(root, ".github/workflows");

const VALID_STEP_KEYS = new Set([
  "id", "if", "name", "uses", "run", "working-directory", "shell",
  "with", "env", "continue-on-error", "timeout-minutes",
]);

const VALID_JOB_KEYS = new Set([
  "name", "needs", "if", "runs-on", "permissions", "environment", "concurrency",
  "outputs", "env", "defaults", "steps", "timeout-minutes", "strategy",
  "continue-on-error", "container", "services", "uses", "with", "secrets",
]);

const VALID_WORKFLOW_KEYS = new Set([
  "name", "on", "run-name", "permissions", "env", "defaults", "concurrency", "jobs",
]);

// Key hop le ben trong `with:` cua cac action docker.
const VALID_WITH_KEYS = new Set([
  "args", "entrypoint", "env", "image", "username", "password", "registry", "server",
  "context", "file", "push", "load", "tags", "labels", "build-args", "cache-from",
  "cache-to", "platform", "provenance", "sbom", "outputs", "no-cache", "pull",
  "shm-size", "driver", "modes", "network", "steps", "add", "remove",
]);

/**
 * Doc file YAML workflow thanh dong, moi dong:
 *   { no, indent, text, key, isItem }
 * Bo qua noi dung cua block scalar (| / >).
 */
function readLines(text) {
  const out = [];
  const raw = text.split("\n");
  let blockIndent = null;
  for (let i = 0; i < raw.length; i++) {
    const line = raw[i];
    const indent = line.length - line.trimStart().length;
    const trimmed = line.trim();

    if (blockIndent !== null) {
      // Trong block scalar: dong trong hoac rong deu thuoc ve block.
      if (trimmed === "" || indent > blockIndent) continue;
      blockIndent = null;
    }
    if (trimmed === "" || trimmed.startsWith("#")) continue;

    const m = trimmed.match(/^(- )?([^:\s][^:]*):(\s|$)/);
    const key = m ? m[2].trim() : null;
    const isItem = Boolean(m && m[1]);
    out.push({ no: i + 1, indent, text: trimmed, key, isItem });

    // Neu dong ket thuc bang block scalar, moi dong sau deu thuoc ve no.
    if (m && /:\s*[|>]\s*$/.test(trimmed)) {
      blockIndent = indent;
    }
  }
  return out;
}

const problems = [];

for (const file of readdirSync(workflowsDir).filter((f) => /\.ya?ml$/.test(f))) {
  const lines = readLines(readFileSync(join(workflowsDir, file), "utf8"));

  // Xac dinh pham vi: workflow -> jobs -> job -> steps -> step
  let inJobs = false;
  let inSteps = false;
  let inWith = false;
  let inStepList = false;
  let jobName = null;
  let stepName = null;
  let stepUses = null;

  for (let i = 0; i < lines.length; i++) {
    const l = lines[i];
    const k = l.key;

    // Bat dau / ket thuc job moi
    if (l.indent === 2 && k === "jobs") {
      inJobs = true;
      continue;
    }
    if (inJobs && l.indent === 2 && k !== "jobs") {
      inJobs = false;
    }

    // Job moi (indent 2, khong phai list item)
    if (inJobs && l.indent === 2 && !l.isItem && k) {
      jobName = k;
      inSteps = false;
      inStepList = false;
      continue;
    }

    // `steps:` cua job
    if (inJobs && l.indent === 4 && k === "steps") {
      inSteps = true;
      continue;
    }
    if (inSteps && l.indent === 4 && k !== "steps") {
      inSteps = false;
    }

    // Step moi (list item `- name:` / `- uses:` o indent 6)
    if (inSteps && l.isItem && l.indent === 6) {
      inStepList = true;
      inWith = false;
      stepName = null;
      stepUses = null;
      if (k === "name" || k === "uses") {
        const v = l.text.slice(l.text.indexOf(":") + 1).trim().replace(/^["']|["']$/g, "");
        if (k === "name") stepName = v;
        else stepUses = v;
      }
      continue;
    }

    if (!inStepList) continue;

    // Key cua step (indent 8)
    if (!l.isItem && l.indent === 8 && k) {
      if (k === "with") {
        inWith = true;
        continue;
      }
      if (k === "name" || k === "uses") {
        const v = l.text.slice(l.text.indexOf(":") + 1).trim().replace(/^["']|["']$/g, "");
        if (k === "name") stepName = v;
        else stepUses = v;
      }
      inWith = false;

      if (!VALID_STEP_KEYS.has(k)) {
        problems.push({
          file,
          line: l.no,
          message:
            `step "${stepName ?? stepUses ?? "?"}" trong job "${jobName}": ` +
            `"${k}" khong phai key hop le cua step.`,
        });
      }
      continue;
    }

    // Key ben trong `with:` (indent 10)
    if (inWith && !l.isItem && l.indent === 10 && k) {
      if (!VALID_WITH_KEYS.has(k) && (stepUses ?? "").startsWith("docker/")) {
        problems.push({
          file,
          line: l.no,
          message:
            `step "${stepName ?? stepUses}" trong job "${jobName}": ` +
            `"${k}" nam ngoai khoi khoi "with:" (thieu 2 khoang indent) -> ` +
            `GitHub se bao loi "workflow file issue".`,
        });
      }
      continue;
    }

    // Bat dau khoi with: khi gap key o indent <= 8
    if (inWith && l.indent <= 8) inWith = false;
  }
}

if (problems.length) {
  for (const p of problems) {
    console.error(`::error file=${p.file},line=${p.line}::${p.message}`);
  }
  console.error(`\nPhat hien ${problems.length} van de trong workflow files.`);
  process.exit(1);
}

console.log("Workflow files: OK - khong co loi key hoac thut lech.");

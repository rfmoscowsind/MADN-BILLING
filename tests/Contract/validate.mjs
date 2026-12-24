import assert from 'node:assert/strict';
import { readFile, stat, writeFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { dirname, isAbsolute, resolve } from 'node:path';

// Run in the isolated QA LXC. Validators live in a separate private runtime:
// npm install --prefix "$QA_CONTRACT_RUNTIME" --ignore-scripts --no-audit --no-fund --save-exact ajv@8.17.1 ajv-formats@3.0.1
// MADN_CONTRACT_CAPTURE=/private/qa/responses.ndjson php vendor/bin/phpunit
// php artisan route:list --json > /private/qa/routes.json
// QA_CONTRACT_RUNTIME=/private/qa/contract node tests/Contract/validate.mjs contracts/openapi.yaml /private/qa/routes.json /private/qa/responses.ndjson
const [contractPath, routesPath, capturePath, reportPath] = process.argv.slice(2);
assert.ok(contractPath && routesPath && capturePath, 'Provide contract, route inventory, and private response capture.');
assert.ok(isAbsolute(process.env.QA_CONTRACT_RUNTIME ?? ''), 'An existing absolute QA validator runtime is required.');
assert.ok(isAbsolute(capturePath) && (await stat(capturePath)).mode % 512 === 384, 'Response captures must have mode 0600.');
assert.ok(!resolve(capturePath).startsWith(resolve(dirname(contractPath), '..') + '/'), 'Keep private captures outside the checkout.');
const require = createRequire(resolve(process.env.QA_CONTRACT_RUNTIME, 'package.json'));
const { default: Ajv2020 } = require('ajv/dist/2020.js');
const { default: addFormats } = require('ajv-formats');
const ajv = new Ajv2020({ strict: false, allErrors: true, validateFormats: true, allowUnionTypes: true });
addFormats(ajv);
const contract = JSON.parse(await readFile(contractPath, 'utf8'));
assert.equal(contract.openapi, '3.1.0');
const rootId = 'urn:madn:openapi';
ajv.addSchema(contract, rootId);
const methods = new Set(['get', 'post', 'put', 'patch', 'delete', 'options', 'head']);
const pointer = part => part.replaceAll('~', '~0').replaceAll('/', '~1');
const lookup = reference => {
    assert.ok(reference.startsWith('#/'), 'Only local contract references are supported by this offline validator.');
    let value = contract;
    for (const part of reference.slice(2).split('/')) value = value?.[part.replaceAll('~1', '/').replaceAll('~0', '~')];
    assert.notEqual(value, undefined, `Dangling contract reference: ${reference}`);
    return value;
};
let referenceCount = 0;
function checkReferences(value) {
    if (!value || typeof value !== 'object') return;
    if (typeof value.$ref === 'string') { lookup(value.$ref); referenceCount++; }
    for (const item of Object.values(value)) checkReferences(item);
}
checkReferences(contract);
let compiledSchemas = 0;
for (const name of Object.keys(contract.components?.schemas ?? {})) {
    ajv.compile({ $ref: `${rootId}#/components/schemas/${pointer(name)}` });
    compiledSchemas++;
}
const operations = [];
const validators = new Map();
for (const [path, item] of Object.entries(contract.paths)) {
    for (const [method, operation] of Object.entries(item)) {
        if (!methods.has(method)) continue;
        const tokens = path.split('/').map(segment => /^\{[^}]+\}$/.test(segment) ? '[^/]+' : segment.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'));
        const entry = { path, method, operation, pattern: new RegExp('^' + tokens.join('/') + '/?$'), literals: path.split('/').filter(part => part && !part.startsWith('{')).length };
        operations.push(entry);
        for (const [status, responseSpec] of Object.entries(operation.responses ?? {})) {
            const response = responseSpec.$ref ? lookup(responseSpec.$ref) : responseSpec;
            for (const [mediaType, content] of Object.entries(response.content ?? {})) {
                if (!content.schema) continue;
                const ref = responseSpec.$ref
                    ? rootId + responseSpec.$ref + '/content/' + pointer(mediaType) + '/schema'
                    : `${rootId}#/paths/${pointer(path)}/${method}/responses/${pointer(status)}/content/${pointer(mediaType)}/schema`;
                validators.set(`${method} ${path} ${status} ${mediaType}`, ajv.compile({ $ref: ref }));
                compiledSchemas++;
            }
        }
    }
}
operations.sort((a, b) => b.literals - a.literals || b.path.length - a.path.length);
const routes = JSON.parse(await readFile(routesPath, 'utf8'));
const actual = new Set(routes.filter(route => route.uri.startsWith('api/v1/') || route.uri === 'payment/tripay/callback')
    .flatMap(route => route.method.toLowerCase().split('|').filter(method => method !== 'head')
        .map(method => `${method} /${(route.uri.startsWith('api/v1/') ? route.uri.slice(7) : route.uri).replace(/\/$/, '')}`)));
const declared = new Set(operations.filter(operation => operation.method !== 'head').map(operation => `${operation.method} ${operation.path.replace(/\/$/, '')}`));
const missingInContract = [...actual].filter(key => !declared.has(key));
const missingInRouter = [...declared].filter(key => !actual.has(key));
const failures = [];
const coverage = new Set();
const responseCoverage = new Set();
const successCoverage = new Set();
const errorValidator = ajv.compile({ $ref: `${rootId}#/components/schemas/Error` });
let rejectedUnknownRoutes = 0;
let checked = 0;
let passed = 0;
for (const line of (await readFile(capturePath, 'utf8')).split('\n')) {
    if (!line.trim()) continue;
    const sample = JSON.parse(line);
    const match = operations.find(operation => operation.method === sample.method && operation.pattern.test(sample.path));
    checked++;
    if (!match) {
        // Negative tests deliberately call absent routes or unsupported verbs.
        // Validate their common error envelope; never invent a supported API.
        const expectedRejection = sample.status === 404 || (sample.status === 405 && operations.some(operation => operation.pattern.test(sample.path)));
        if (expectedRejection && errorValidator(sample.body)) {
            rejectedUnknownRoutes++;
            passed++;
        } else failures.push({ sample: checked, kind: 'undocumented_operation', method: sample.method, status: sample.status });
        continue;
    }
    const operationKey = `${match.method} ${match.path}`;
    coverage.add(operationKey);
    const status = String(sample.status);
    const documentedStatus = match.operation.responses?.[status] ? status : match.operation.responses?.default ? 'default' : null;
    if (!documentedStatus) { failures.push({ sample: checked, operation: operationKey, status, kind: 'undocumented_status' }); continue; }
    responseCoverage.add(`${operationKey} ${status}`);
    const mediaType = sample.media_type ?? 'application/json';
    const validator = validators.get(`${operationKey} ${documentedStatus} ${mediaType}`);
    if (!validator) {
        if (sample.body !== null && sample.body !== '') failures.push({ sample: checked, operation: operationKey, status, media_type: mediaType, kind: 'undocumented_response_body' });
        else {
            passed++;
            if (sample.status >= 200 && sample.status < 300) successCoverage.add(operationKey);
        }
        continue;
    }
    if (validator(sample.body)) {
        passed++;
        if (sample.status >= 200 && sample.status < 300) successCoverage.add(operationKey);
    }
    else failures.push({ sample: checked, operation: operationKey, status, kind: 'schema_mismatch', errors: validator.errors.map(error => ({ keyword: error.keyword, instancePath: error.instancePath, schemaPath: error.schemaPath, message: error.message, params: error.params })) });
}
const newOperations = operations.filter(entry => entry.operation['x-completion-run'] === 'v2').map(entry => `${entry.method} ${entry.path}`);
const unverifiedNewOperations = newOperations.filter(key => !successCoverage.has(key));
const report = {
    ok: checked > 0 && failures.length === 0 && missingInContract.length === 0 && missingInRouter.length === 0 && unverifiedNewOperations.length === 0,
    scope: 'OpenAPI 3.1 response schemas from synthetic Laravel HTTP tests; route inventory and local references; CSV columns separately asserted by feature tests',
    contract_version: contract.info.version, declared_operations: declared.size, actual_operations: actual.size,
    compiled_schemas: compiledSchemas, checked_references: referenceCount,
    responses_checked: checked, responses_passed: passed, responses_failed: failures.length,
    covered_operations: coverage.size, covered_operation_status_pairs: responseCoverage.size,
    negative_route_errors_validated: rejectedUnknownRoutes,
    new_operations_requiring_success: newOperations.length,
    unverified_new_operations: unverifiedNewOperations,
    unobserved_operations: [...declared].filter(key => !coverage.has(key)),
    missing_in_contract: missingInContract, missing_in_router: missingInRouter, failures,
};
if (reportPath) await writeFile(reportPath, JSON.stringify(report, null, 2) + '\n', { mode: 0o600 });
console.log(JSON.stringify({ ...report, failures: failures.slice(0, 25) }, null, 2));
process.exitCode = report.ok ? 0 : 1;

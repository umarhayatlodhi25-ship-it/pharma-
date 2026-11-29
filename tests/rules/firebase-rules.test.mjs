/**
 * Firebase Emulator Suite Security Rules Tests
 *
 * Prerequisites:
 *   npm install --save-dev @firebase/rules-unit-testing
 * Run:
 *   firebase emulators:exec --only firestore,storage "node --test tests/rules/firebase-rules.test.mjs"
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import {
  initializeTestEnvironment,
  assertFails,
  assertSucceeds,
} from '@firebase/rules-unit-testing';

const PROJECT_ID = 'pharma-rules-test';

let testEnv;

test.before(async () => {
  testEnv = await initializeTestEnvironment({
    projectId: PROJECT_ID,
    firestore: {
      rules: fs.readFileSync('firestore.rules', 'utf8'),
      host: '127.0.0.1',
      port: 8080,
    },
    storage: {
      rules: fs.readFileSync('storage.rules', 'utf8'),
      host: '127.0.0.1',
      port: 9199,
    },
  });
});

test.after(async () => {
  if (testEnv) await testEnv.cleanup();
});

test('Firestore: denies unauthenticated access by default', async () => {
  const unauthDb = testEnv.unauthenticatedContext().firestore();
  await assertFails(unauthDb.doc('pharmacies/ph-a/branches/br-1/sales/s1').get());
  await assertFails(unauthDb.doc('unmatched/doc1').set({ foo: 'bar' }));
});

test('Firestore: enforces cross-pharmacy and cross-branch isolation', async () => {
  const phAdminB = testEnv.authenticatedContext('admin-b', {
    pharmacy_id: 'ph-b',
    branch_id: 'br-1',
    role: 'admin',
  }).firestore();

  const branch1StaffA = testEnv.authenticatedContext('cashier-a1', {
    pharmacy_id: 'ph-a',
    branch_id: 'br-1',
    role: 'cashier',
  }).firestore();

  // Cross-pharmacy read/write denied
  await assertFails(phAdminB.doc('pharmacies/ph-a/branches/br-1/medicines/m1').get());
  await assertFails(phAdminB.doc('pharmacies/ph-a/branches/br-1/medicines/m1').set({ name: 'X' }));

  // Cross-branch read denied for branch cashier
  await assertFails(branch1StaffA.doc('pharmacies/ph-a/branches/br-2/medicines/m1').get());

  // Same-pharmacy admin can read Pharmacy A branch
  const phAdminA = testEnv.authenticatedContext('admin-a', {
    pharmacy_id: 'ph-a',
    branch_id: 'br-1',
    role: 'admin',
  }).firestore();
  await assertSucceeds(phAdminA.doc('pharmacies/ph-a/branches/br-1/medicines/m1').set({ name: 'Panadol' }));
});

test('Storage: enforces pharmacy-scoped admin and blocks cross-pharmacy reads', async () => {
  const phAdminB = testEnv.authenticatedContext('admin-b', {
    pharmacy_id: 'ph-b',
    branch_id: 'br-1',
    role: 'admin',
  }).storage();

  const phAdminA = testEnv.authenticatedContext('admin-a', {
    pharmacy_id: 'ph-a',
    branch_id: 'br-1',
    role: 'admin',
  }).storage();

  // Pharmacy B admin CANNOT read Pharmacy A branch documents, products, or attachments
  await assertFails(phAdminB.ref('pharmacies/ph-a/branches/br-1/documents/doc.pdf').getDownloadURL());
  await assertFails(phAdminB.ref('pharmacies/ph-a/branches/br-1/products/img.png').getDownloadURL());
  await assertFails(phAdminB.ref('pharmacies/ph-a/branches/br-1/attachments/rx.pdf').getDownloadURL());

  // Unmatched path denied
  await assertFails(phAdminA.ref('public/evil.exe').putString('MZ', 'raw'));
});


import assert from "node:assert/strict";
import test from "node:test";
import { distanceMeters, normalizePlaceName } from "./places.js";

test("normalizes names independent of accents and punctuation", () => {
  assert.equal(normalizePlaceName("  Schronisko Łąkowe! "), "schronisko lakowe");
});

test("calculates distance between nearby coordinates", () => {
  const distance = distanceMeters(52.2297, 21.0122, 52.2307, 21.0122);
  assert.ok(distance > 110 && distance < 112);
});

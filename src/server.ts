import { randomUUID } from "node:crypto";
import { compare, hash } from "bcryptjs";
import Fastify, {
  type FastifyInstance,
  type FastifyReply,
  type FastifyRequest
} from "fastify";
import jwt from "@fastify/jwt";
import type { ResultSetHeader, RowDataPacket } from "mysql2";
import { z } from "zod";
import { config } from "./config.js";
import { db } from "./db.js";
import { distanceMeters, normalizePlaceName } from "./places.js";

type UserRole = "user" | "admin";
type JwtClaims = { sub: string; role: UserRole };
type PlaceRow = RowDataPacket & {
  id: string;
  name: string;
  description: string | null;
  address: string | null;
  category: string;
  latitude: number;
  longitude: number;
  has_accommodation: number;
  has_food: number;
  visibility: "private" | "public";
  status: "pending" | "approved" | "rejected";
};

declare module "@fastify/jwt" {
  interface FastifyJWT {
    payload: JwtClaims;
    user: JwtClaims;
  }
}

const registerSchema = z.object({
  email: z.string().email().max(254),
  password: z.string().min(10).max(128)
});
const loginSchema = z.object({
  email: z.string().email().max(254),
  password: z.string().min(1).max(128)
});
const placeSchema = z.object({
  name: z.string().trim().min(2).max(150),
  description: z.string().trim().max(10_000).nullable().optional(),
  address: z.string().trim().max(255).nullable().optional(),
  category: z.string().trim().min(2).max(64),
  latitude: z.number().min(-90).max(90),
  longitude: z.number().min(-180).max(180),
  hasAccommodation: z.boolean().default(false),
  hasFood: z.boolean().default(false),
  visibility: z.enum(["private", "public"]).default("private"),
  confirmDistinct: z.boolean().default(false)
});
const nearbyQuerySchema = z.object({
  lat: z.coerce.number().min(-90).max(90),
  lng: z.coerce.number().min(-180).max(180),
  radiusMeters: z.coerce.number().int().min(100).max(50_000).default(10_000),
  limit: z.coerce.number().int().min(1).max(100).default(50),
  food: z.enum(["true", "false"]).optional(),
  accommodation: z.enum(["true", "false"]).optional()
});
const imageSchema = z.object({
  imageUrl: z.string().url().max(2048),
  caption: z.string().trim().max(255).nullable().optional()
});
const ratingSchema = z.object({ score: z.number().int().min(1).max(5) });
const userPlaceSchema = z.object({ status: z.enum(["planned", "visited"]) });
const reviewSchema = z.object({ status: z.enum(["approved", "rejected"]) });

function parseOrReply<T>(
  schema: z.ZodType<T>,
  value: unknown,
  reply: FastifyReply
): T | undefined {
  const parsed = schema.safeParse(value);
  if (!parsed.success) {
    reply.code(400).send({ error: "INVALID_REQUEST", details: parsed.error.flatten() });
    return undefined;
  }
  return parsed.data;
}

async function authenticate(request: FastifyRequest): Promise<void> {
  await request.jwtVerify();
}

async function findNearbyCandidates(latitude: number, longitude: number): Promise<
  Array<{
    id: string;
    name: string;
    address: string | null;
    category: string;
    distanceMeters: number;
  }>
> {
  const latitudeDelta = 100 / 111_320;
  const longitudeDelta =
    100 / (111_320 * Math.max(Math.abs(Math.cos((latitude * Math.PI) / 180)), 0.01));
  const [rows] = await db.execute<PlaceRow[]>(
    `SELECT id, name, address, category, latitude, longitude
       FROM places
      WHERE visibility = 'public'
        AND status IN ('pending', 'approved')
        AND latitude BETWEEN ? AND ?
        AND longitude BETWEEN ? AND ?`,
    [
      latitude - latitudeDelta,
      latitude + latitudeDelta,
      longitude - longitudeDelta,
      longitude + longitudeDelta
    ]
  );

  return rows
    .map((place) => ({
      id: place.id,
      name: place.name,
      address: place.address,
      category: place.category,
      distanceMeters: Math.round(
        distanceMeters(latitude, longitude, place.latitude, place.longitude)
      )
    }))
    .filter((place) => place.distanceMeters <= 100)
    .sort((left, right) => left.distanceMeters - right.distanceMeters);
}

export function createServer(): FastifyInstance {
  const app = Fastify({ logger: true });

  app.register(jwt, { secret: config.JWT_SECRET, sign: { expiresIn: "15m" } });

  app.get("/", async () => ({
    name: "Zwiedzak API",
    status: "ok",
    health: "/health",
    docs: "README.md"
  }));

  app.get("/health", async () => ({ status: "ok" }));

  app.post("/api/v1/auth/register", async (request, reply) => {
    const body = parseOrReply(registerSchema, request.body, reply);
    if (!body) return;

    const email = body.email.trim().toLowerCase();
    const userId = randomUUID();
    const passwordHash = await hash(body.password, 12);
    try {
      await db.execute(
        "INSERT INTO users (id, email, password_hash) VALUES (?, ?, ?)",
        [userId, email, passwordHash]
      );
    } catch (error) {
      if (
        typeof error === "object" &&
        error !== null &&
        "code" in error &&
        error.code === "ER_DUP_ENTRY"
      ) {
        return reply.code(409).send({ error: "EMAIL_ALREADY_REGISTERED" });
      }
      throw error;
    }

    const accessToken = app.jwt.sign({ sub: userId, role: "user" });
    return reply.code(201).send({ accessToken, tokenType: "Bearer", expiresIn: 900 });
  });

  app.post("/api/v1/auth/login", async (request, reply) => {
    const body = parseOrReply(loginSchema, request.body, reply);
    if (!body) return;

    const [rows] = await db.execute<(RowDataPacket & {
      id: string;
      password_hash: string;
      role: UserRole;
    })[]>("SELECT id, password_hash, role FROM users WHERE email = ? LIMIT 1", [
      body.email.trim().toLowerCase()
    ]);
    const user = rows[0];
    if (!user || !(await compare(body.password, user.password_hash))) {
      return reply.code(401).send({ error: "INVALID_CREDENTIALS" });
    }
    const accessToken = app.jwt.sign({ sub: user.id, role: user.role });
    return { accessToken, tokenType: "Bearer", expiresIn: 900 };
  });

  app.get("/api/v1/places/nearby", async (request, reply) => {
    const query = parseOrReply(nearbyQuerySchema, request.query, reply);
    if (!query) return;

    const radiusMeters = query.radiusMeters ?? 10_000;
    const limit = query.limit ?? 50;
    const latitudeDelta = radiusMeters / 111_320;
    const longitudeDelta =
      radiusMeters /
      (111_320 * Math.max(Math.abs(Math.cos((query.lat * Math.PI) / 180)), 0.01));
    const conditions = [
      "p.visibility = 'public'",
      "p.status = 'approved'",
      "p.latitude BETWEEN ? AND ?",
      "p.longitude BETWEEN ? AND ?"
    ];
    const parameters: Array<string | number> = [
      query.lng,
      query.lat,
      query.lat - latitudeDelta,
      query.lat + latitudeDelta,
      query.lng - longitudeDelta,
      query.lng + longitudeDelta
    ];
    if (query.food !== undefined) {
      conditions.push("p.has_food = ?");
      parameters.push(query.food === "true" ? 1 : 0);
    }
    if (query.accommodation !== undefined) {
      conditions.push("p.has_accommodation = ?");
      parameters.push(query.accommodation === "true" ? 1 : 0);
    }
    parameters.push(radiusMeters, limit);

    const [rows] = await db.execute<RowDataPacket[]>(
      `SELECT p.id, p.name, p.description, p.address, p.category, p.latitude, p.longitude,
              p.has_accommodation AS hasAccommodation, p.has_food AS hasFood,
              ROUND(ST_Distance_Sphere(POINT(p.longitude, p.latitude), POINT(?, ?))) AS distanceMeters,
              COALESCE(AVG(r.score), 0) AS averageRating,
              COUNT(r.user_id) AS ratingsCount
         FROM places p
         LEFT JOIN place_ratings r ON r.place_id = p.id
        WHERE ${conditions.join(" AND ")}
        GROUP BY p.id
       HAVING distanceMeters <= ?
        ORDER BY distanceMeters ASC
        LIMIT ?`,
      parameters
    );
    return { items: rows, count: rows.length };
  });

  app.get<{ Params: { id: string } }>("/api/v1/places/:id", async (request, reply) => {
    const [placeRows] = await db.execute<(PlaceRow & RowDataPacket & {
      owner_id: string;
      averageRating: number;
      ratingsCount: number;
    })[]>(
      `SELECT p.id, p.owner_id, p.name, p.description, p.address, p.category,
              p.latitude, p.longitude, p.has_accommodation, p.has_food,
              p.visibility, p.status, COALESCE(AVG(r.score), 0) AS averageRating,
              COUNT(r.user_id) AS ratingsCount
         FROM places p
         LEFT JOIN place_ratings r ON r.place_id = p.id
        WHERE p.id = ?
        GROUP BY p.id`,
      [request.params.id]
    );
    const place = placeRows[0];
    if (!place) return reply.code(404).send({ error: "PLACE_NOT_FOUND" });

    let userId: string | undefined;
    if (request.headers.authorization) {
      try {
        await request.jwtVerify();
        userId = request.user.sub;
      } catch {
        return reply.code(401).send({ error: "INVALID_OR_EXPIRED_TOKEN" });
      }
    }
    if (
      (place.visibility === "public" && place.status !== "approved") ||
      (place.visibility === "private" && place.owner_id !== userId)
    ) {
      return reply.code(404).send({ error: "PLACE_NOT_FOUND" });
    }

    const [images] = await db.execute<RowDataPacket[]>(
      `SELECT id, image_url AS imageUrl, caption, created_at AS createdAt
         FROM place_images WHERE place_id = ? ORDER BY created_at`,
      [place.id]
    );
    const { owner_id: ownerId, ...details } = place;
    void ownerId;
    return { ...details, images };
  });

  app.post("/api/v1/places", { preHandler: authenticate }, async (request, reply) => {
    const body = parseOrReply(placeSchema, request.body, reply);
    if (!body) return;

    const normalizedName = normalizePlaceName(body.name);
    if (body.visibility === "public" && !body.confirmDistinct) {
      const candidates = await findNearbyCandidates(body.latitude, body.longitude);
      const sameName = candidates.filter(
        (candidate) => normalizePlaceName(candidate.name) === normalizedName
      );
      if (sameName.length > 0) {
        return reply.code(409).send({
          error: "POSSIBLE_DUPLICATES",
          message: "Sprawdź, czy to miejsce już istnieje.",
          candidates: sameName
        });
      }
      if (candidates.length > 0) {
        return reply.code(409).send({
          error: "NEARBY_PLACES_REQUIRE_CONFIRMATION",
          message: "W pobliżu są już inne miejsca. Potwierdź, że dodajesz nowe miejsce.",
          candidates
        });
      }
    }

    const id = randomUUID();
    const status = body.visibility === "public" ? "pending" : "approved";
    await db.execute(
      `INSERT INTO places
        (id, owner_id, name, normalized_name, description, address, category,
         latitude, longitude, has_accommodation, has_food, visibility, status)
       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)`,
      [
        id,
        request.user.sub,
        body.name,
        normalizedName,
        body.description ?? null,
        body.address ?? null,
        body.category,
        body.latitude,
        body.longitude,
        body.hasAccommodation,
        body.hasFood,
        body.visibility,
        status
      ] as const
    );
    return reply.code(201).send({ id, status, visibility: body.visibility });
  });

  app.get("/api/v1/me/places", { preHandler: authenticate }, async (request, reply) => {
    const query = parseOrReply(
      z.object({ status: z.enum(["planned", "visited"]).optional() }),
      request.query,
      reply
    );
    if (!query) return;
    const [rows] = await db.execute<RowDataPacket[]>(
      `SELECT p.id, p.name, p.address, p.category, p.latitude, p.longitude,
              up.status AS visitStatus, up.updated_at AS updatedAt
         FROM user_places up
         JOIN places p ON p.id = up.place_id
        WHERE up.user_id = ? AND (? IS NULL OR up.status = ?)
        ORDER BY up.updated_at DESC`,
      [request.user.sub, query.status ?? null, query.status ?? null]
    );
    return { items: rows };
  });

  app.put<{ Params: { id: string } }>(
    "/api/v1/places/:id/me",
    { preHandler: authenticate },
    async (request, reply) => {
      const body = parseOrReply(userPlaceSchema, request.body, reply);
      if (!body) return;
      const [places] = await db.execute<RowDataPacket[]>(
        `SELECT id FROM places
          WHERE id = ? AND ((visibility = 'public' AND status = 'approved') OR owner_id = ?)
          LIMIT 1`,
        [request.params.id, request.user.sub]
      );
      if (places.length === 0) return reply.code(404).send({ error: "PLACE_NOT_FOUND" });
      await db.execute(
        `INSERT INTO user_places (user_id, place_id, status) VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE status = VALUES(status)`,
        [request.user.sub, request.params.id, body.status]
      );
      return { placeId: request.params.id, status: body.status };
    }
  );

  app.post<{ Params: { id: string } }>(
    "/api/v1/places/:id/images",
    { preHandler: authenticate },
    async (request, reply) => {
      const body = parseOrReply(imageSchema, request.body, reply);
      if (!body) return;
      if (new URL(body.imageUrl).protocol !== "https:") {
        return reply.code(400).send({ error: "IMAGE_URL_MUST_USE_HTTPS" });
      }
      const [places] = await db.execute<RowDataPacket[]>(
        `SELECT id FROM places
          WHERE id = ? AND ((visibility = 'public' AND status = 'approved') OR owner_id = ?)
          LIMIT 1`,
        [request.params.id, request.user.sub]
      );
      if (places.length === 0) return reply.code(404).send({ error: "PLACE_NOT_FOUND" });
      const imageId = randomUUID();
      await db.execute(
        "INSERT INTO place_images (id, place_id, added_by, image_url, caption) VALUES (?, ?, ?, ?, ?)",
        [imageId, request.params.id, request.user.sub, body.imageUrl, body.caption ?? null]
      );
      return reply.code(201).send({ id: imageId });
    }
  );

  app.post<{ Params: { id: string } }>(
    "/api/v1/places/:id/ratings",
    { preHandler: authenticate },
    async (request, reply) => {
      const body = parseOrReply(ratingSchema, request.body, reply);
      if (!body) return;
      const [places] = await db.execute<RowDataPacket[]>(
        "SELECT id FROM places WHERE id = ? AND visibility = 'public' AND status = 'approved' LIMIT 1",
        [request.params.id]
      );
      if (places.length === 0) return reply.code(404).send({ error: "PLACE_NOT_FOUND" });
      await db.execute(
        `INSERT INTO place_ratings (user_id, place_id, score) VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE score = VALUES(score)`,
        [request.user.sub, request.params.id, body.score]
      );
      return { placeId: request.params.id, score: body.score };
    }
  );

  app.patch<{ Params: { id: string } }>(
    "/api/v1/admin/places/:id",
    { preHandler: authenticate },
    async (request, reply) => {
      if (request.user.role !== "admin") {
        return reply.code(403).send({ error: "ADMIN_REQUIRED" });
      }
      const body = parseOrReply(reviewSchema, request.body, reply);
      if (!body) return;
      const [result] = await db.execute<ResultSetHeader>(
        "UPDATE places SET status = ? WHERE id = ? AND visibility = 'public'",
        [body.status, request.params.id]
      );
      if (result.affectedRows === 0) return reply.code(404).send({ error: "PLACE_NOT_FOUND" });
      return { id: request.params.id, status: body.status };
    }
  );

  return app;
}

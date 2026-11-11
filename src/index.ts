import { createServer } from "./server.js";
import { config } from "./config.js";
import { db } from "./db.js";

const app = createServer();

try {
  await db.query("SELECT 1");
  await app.listen({ port: config.PORT, host: config.HOST });
} catch (error) {
  app.log.error(error, "Failed to start Zwiedzak API");
  await db.end();
  process.exitCode = 1;
}

for (const signal of ["SIGINT", "SIGTERM"] as const) {
  process.on(signal, () => {
    void app.close().then(() => db.end());
  });
}

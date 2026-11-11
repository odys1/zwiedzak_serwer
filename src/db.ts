import mysql from "mysql2/promise";
import { config } from "./config.js";

const databaseUrl = new URL(config.DATABASE_URL);
if (databaseUrl.protocol !== "mysql:") {
  throw new Error("DATABASE_URL must use the mysql:// scheme");
}

export const db = mysql.createPool({
  host: databaseUrl.hostname,
  port: Number(databaseUrl.port || 3306),
  user: decodeURIComponent(databaseUrl.username),
  password: decodeURIComponent(databaseUrl.password),
  database: decodeURIComponent(databaseUrl.pathname.slice(1)),
  connectionLimit: 10,
  decimalNumbers: true,
  timezone: "Z"
});

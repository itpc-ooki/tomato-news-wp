# Tomato News – Static WordPress Infrastructure

## Project Summary

Tomato News is a **Static WordPress Website** powered by Docker and AWS.

WordPress is used only as a CMS.
The public website is served from static HTML/JS/CSS files stored on Amazon S3 and delivered via CloudFront.

The system uses a **queue-based static build architecture** to prevent unnecessary rebuilds and CloudFront invalidation loops.

---

# Architecture Overview

WordPress (EC2, Docker)
    ↓
auto-static-build-queue.php
    ↓
Queue (WordPress option)
    ↓
static_builder container (30-sec loop)
    ↓
Generate /static
    ↓
S3 Sync (if ENABLE_S3_SYNC=1)
    ↓
CloudFront Invalidation (if ENABLE_CLOUDFRONT_INVALIDATION=1)
    ↓
Public Site

---

# Tech Stack

| Component | Technology |
|-----------|------------|
| CMS | WordPress |
| Static Builder | Custom Docker container loop |
| Database | MySQL |
| Hosting | Amazon S3 |
| CDN | CloudFront |
| DNS | Route53 |
| Containerization | Docker Compose |
| Infrastructure | AWS EC2 |

---

# Directory Structure

```

static-src/      → Source templates
static/          → Generated output
wp-content/      → WordPress core assets
docker-compose.yml
.env.stg

```

---

# Static Build Flow (Queue-Based)

Admin Save / Update / Trash
    ↓
Queue is updated
    ↓
Builder checks every 30 seconds
    ↓
If queue empty → SKIP
If queue has items → BUILD
    ↓
Update /static
    ↓
S3 sync
    ↓
CloudFront invalidation
    ↓
Queue cleared

No cron is used.

---

# Important Environment Variables

```

BUILD_INTERVAL_SECONDS=30
STATIC_OUTPUT_DIR=/var/www/html/static

ENABLE_S3_SYNC=1
ENABLE_CLOUDFRONT_INVALIDATION=1

AWS_REGION=ap-northeast-1
S3_BUCKET=tomatonews-static-stg
TOMATO_STATIC_S3_TARGET=s3://tomatonews-static-stg/static

CLOUDFRONT_DISTRIBUTION_ID=E2MX9QJVMTMZMM
CLOUDFRONT_INVALIDATION_PATHS=/static/*

```

---

# Docker Usage

## Start Containers

```

docker compose --env-file .env.stg up -d

```

## Restart Containers

```

docker compose --env-file .env.stg down
docker compose --env-file .env.stg up -d

```

## Check Status

```

docker compose ps

```

## Check Builder Logs

```

docker compose logs -f static_builder

```

Expected message when idle:

```

Skip: empty queue

```

---

# S3 Structure

Bucket: tomatonews-static-stg

```

/static
/tomato
/negi
/ichigo

```

Only `/static` is uploaded.
Root bucket is not used for website files.

---

# Public URLs

S3 Website:
http://tomatonews-static-stg.s3-website-ap-northeast-1.amazonaws.com/static/tomato/index.html

CloudFront:
https://stg-tomato.agrinews.jp/

---

# Development vs Staging

| Environment | Purpose |
|------------|----------|
| Local | Template development |
| Staging | Static build verification |
| Production | Public release (planned separation) |

---

## Negi newspaper migration

Run this once per WordPress database after deploying the Negi code. The first command previews the migration. The second applies it and queues the Negi static build.

```sh
docker compose --env-file .env.stg exec -T static_builder \
  wp --path=/var/www/html --allow-root negi migrate-newspaper

docker compose --env-file .env.stg exec -T static_builder \
  wp --path=/var/www/html --allow-root negi migrate-newspaper --apply
```

Use `.env.local` for local development and the deployment's production env file for production. The migration reuses the existing ねぎ新聞 master or creates it when missing. It sets both the newspaper slug and the output directory to `negi`.

## Negi article types and menu

After deploying the code and setting up the Negi newspaper master, preview and apply the menu migration in the staging and production WordPress databases. The migration also updates settings on databases where it has already run.

```sh
docker compose --env-file .env.stg exec -T static_builder \
  wp --path=/var/www/html --allow-root negi migrate-article-types

docker compose --env-file .env.stg exec -T static_builder \
  wp --path=/var/www/html --allow-root negi migrate-article-types --apply
```

The migration reuses article types already assigned to Negi and creates missing types for Negi. It saves the menu order and URLs in 新聞マスタ and queues a Negi build.

After the build is published, check the seven entries in `/static/negi/menu.json` against this order and these destinations.

| Order | Menu | Destination |
|---:|---|---|
| 1 | お役立ちコラム | `./list.html` filtered by 記事タイプ |
| 2 | 特集・レポート | `./list.html` filtered by 記事タイプ |
| 3 | ＪＡ部会アンケート | `./survey.html` |
| 4 | ネギ品種名鑑 | `./variety.html` |
| 5 | 動画チャンネル | `./web-seminar.html` |
| 6 | 病害虫情報 | `./pest-control.html` |
| 7 | 日本農業新聞記事 | `./list.html` filtered by 記事タイプ |

## Negi market data

After setting up the Negi newspaper, run `wp negi market seed` to preview the migration and `wp negi market seed --apply` to create the missing 市況データ entries. The initial price and volume are zero, and the date uses the WordPress site’s current date. Existing entries for 白ネギ、青ネギ、小ネギ are preserved. Applying the migration queues a Negi build.

## Negi member accounts

Run `wp member-registration migrate-paper-email` in the target WordPress environment to check the member email index. Use `--apply` only if the command reports the legacy global email index is ready to migrate. The per-paper index allows the same email address to register once per paper.

When deploying Negi membership, include the generated `static/account/`, `static/auth.js`, `static/app.js`, and `static/style.css` when publishing the shared files. The paper queue publishes Negi’s files under `static/negi/`. Verify registration and logout on the Negi staging hostname after the shared files and WordPress code are deployed.

---

# What NOT To Do

- Do NOT use cron
- Do NOT manually run wp static-build in production
- Do NOT upload files directly to S3 root
- Do NOT enable S3_PREFIX
- Do NOT disable queue system

---

# Current Status (2026)

✔ Queue-based build working  
✔ No automatic invalidation loop  
✔ S3 sync stable  
✔ CloudFront invalidation triggered only on content change  
✔ Route53 + SSL working  
✔ Staging fully operational  

Production separation pending.


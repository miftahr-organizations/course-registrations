# Deploy & rollback (CD)

```
merge to master ─▶ Jenkins: Build ─▶ Lint ─▶ Test ─▶ Package ─────────────▶ Deploy
                                                  │ docker build app+web    │ ssh prod: deploy.sh deploy sha-xxxxxxx
                                                  │ tag sha-<commit>        │   1. backup DB (backups/)
                                                  ▼ push to registry        │   2. migrate --force (new image)
                                        ghcr.io/miftahr-organizations/      │   3. switch app+web, check /up
                                        course-registrations-{app,web}      │   4. unhealthy → back to old image
                                                                            ▼
Rollback: Grafana dashboard ▸ "Roll back to previous version" or a version in "Release history"
          → Jenkins master job opens with ROLLBACK_TO pre-filled (Build With Parameters plugin) ▸ Build
          (or directly: Jenkins master job ▸ Build with Parameters ▸ ROLLBACK_TO = previous | sha-xxxxxxx)
          → deploy.sh rollback <tag>: switch images only, NO migrations (schema stays: expand → contract)
```

| File | Where it runs | Purpose |
|---|---|---|
| `../docker/prod/Dockerfile` | Jenkins (Package) | Builds `app` (PHP-FPM + code + assets) and `web` (nginx + public/) |
| `compose.prod.yaml` | Prod server | nginx → app → MySQL. The version is `APP_TAG`, set by `deploy.sh` |
| `deploy.sh` | Prod server | `deploy <tag>`, `rollback [<tag>\|previous]`, `seed` (once), `status` |

The server keeps its state next to the script: `current_tag`, `previous_tag`, `releases.log` (who deployed what and when) and `backups/`.

Disk: the server keeps only the images of `current_tag` and `previous_tag` (older ones are pulled again
from the registry if you roll back to them), and the last 10 backups. Jenkins removes old images and
build cache from its build daemon after every build.

## One-time setup: production server
1. Install Docker (with the compose plugin) and create a `deploy` user in the `docker` group.
2. Create `/opt/course-registrations`, owned by `deploy`.
3. Create `/opt/course-registrations/.env` (chmod 600), based on `.env.example`, with:
   - `REGISTRY=ghcr.io/miftahr-organizations`;
   - `APP_ENV=production`, `APP_DEBUG=false`, a new `APP_KEY`;
   - real DB passwords;
   - `LOG_CHANNEL=stderr`, so the logs go to `docker logs` (and from there to Loki);
   - optional: `GRAFANA_URL` and `GRAFANA_ANNOTATION_TOKEN` (printed by `ci-cd-pipeline/monitoring/grafana/create-deploy-token.sh`).
     With them, every deploy, rollback and failed deploy draws a line on the Grafana dashboards.
     Without them, `deploy.sh` skips this step, and a Grafana problem never fails a deploy.
4. As `deploy`, run `docker login ghcr.io` with a token that has `read:packages`.
5. Add Jenkins' public key to `~deploy/.ssh/authorized_keys`.

## One-time setup: Jenkins (`ci-cd-pipeline/`)
- Plugin: `ssh-agent` (already added to `jenkins/plugins.txt`, then rebuild the image).
- Credentials. Add them to JCasC, because JCasC replaces the whole store on every restart:
  ```yaml
  - usernamePassword:            # push images (GitHub user + classic PAT with write:packages)
      id: "registry-creds"
      username: "${GHCR_USER:-}"
      password: "${GHCR_TOKEN:-}"
  - basicSSHUserPrivateKey:      # ssh deploy@prod
      id: "prod-ssh"
      username: "${PROD_USER:-deploy}"
      privateKeySource:
        directEntry:
          privateKey: "${readFile:/run/secrets/prod-ssh-key}"
  ```
- Global environment variables (JCasC `jenkins.globalNodeProperties` → `envVars`): `PROD_HOST`, `PROD_USER=deploy`, `PROD_DIR=/opt/course-registrations`.

## First deploy: demo data (once)
After the first successful Deploy, the database has the tables but no users. Fill it once:
```
sudo -iu deploy /opt/course-registrations/deploy.sh seed
```
This runs `DatabaseSeeder` (no Faker, so it works with the `--no-dev` image) and creates the demo
accounts (`admin@example.com`, `budi@example.com`, `raka@example.com`, ... password `password`).
**Change these passwords, or don't seed, before the app is reachable from the internet.**

## Break-glass (Jenkins is down)
```
ssh deploy@prod
/opt/course-registrations/deploy.sh status
DEPLOY_USER=<your-name> /opt/course-registrations/deploy.sh rollback previous
```
This runs the same script with the same steps, and it is still recorded in `releases.log`.

## Rules that make rollback safe
- Images are **immutable** and tagged by commit (`sha-xxxxxxx`), never `latest`. Keep old tags in the registry.
- Migrations must be **backward compatible** (expand → contract). A rollback never runs `down()`.
- Restoring a file from `backups/` is disaster recovery: it loses every write made since that backup.

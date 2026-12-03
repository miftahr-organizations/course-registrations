// CI/CD pipeline for Jenkins
//   every branch/PR : Build -> Lint -> Test             (CI: Jenkins is the only CI for this repository)
//   master only     : ... -> Package -> Deploy          (CD: merge to master = production)
//   rollback        : "Build with Parameters" on master, ROLLBACK_TO = previous | sha-xxxxxxx
//                     -> skips everything else and only switches production to that image
//   security run    : nightly on master (02:00 WIB), or "Build with Parameters" with
//                     RUN_SECURITY_STACK on any branch: Build -> Lint -> Test -> Security Stack
//                     (tests/Stack: races, floods, MySQL stop). Never packages or deploys.
//
// Production runs deploy/deploy.sh on the server (over SSH). The same script is the
// break-glass path when Jenkins is down, so a manual rollback does exactly the same steps.
//
// Each stage reports its own GitHub check ("Jenkins: Build", "Jenkins: Lint", "Jenkins: Test").
// That shows which gate failed, and the ruleset can require each one.
// Every step runs inside the CI image (docker/ci/Dockerfile), never directly on the Jenkins server.
// One exception: Security Stack runs tests/Stack/run-all.sh on Jenkins itself, because the script
// drives `docker compose` (start the stack, stop MySQL) and the CI image has no Docker CLI.
// "Jenkins: Security Stack" must NOT be a required check: it never runs on a normal PR build.

def ciImage  // built once in Build, reused by Lint and Test

// Images are pushed here by Package and pulled by the production server
def REGISTRY = 'ghcr.io/miftahr-organizations'
// The production server (PROD_HOST, PROD_USER, PROD_DIR) comes from Jenkins global
// environment variables (JCasC), not from this file

// A rollback = a manual build of master with ROLLBACK_TO set. Only then are CI stages skipped.
def isRollback() {
    return env.BRANCH_NAME == 'master' && params.ROLLBACK_TO?.trim()
}

// A security run = the nightly timer build, or a manual build with RUN_SECURITY_STACK ticked.
// It runs the slow, destructive stack tests and never packages or deploys.
def isSecurityRun() {
    def byTimer = !currentBuild.getBuildCauses('hudson.triggers.TimerTrigger$TimerTriggerCause').isEmpty()
    return !isRollback() && (byTimer || params.RUN_SECURITY_STACK)
}

// Run a command on the production server (SSH key from the "prod-ssh" credential)
def onProd(String command) {
    sshagent(credentials: ['prod-ssh']) {
        withEnv(["REMOTE_CMD=${command}"]) {
            sh 'ssh -o StrictHostKeyChecking=accept-new "$PROD_USER@$PROD_HOST" "$REMOTE_CMD"'
        }
    }
}

// Named Docker volumes keep downloads between builds (the Jenkins version of actions/cache)
def CACHE_ARGS = '-v ci-composer-cache:/tmp/composer-cache -v ci-npm-cache:/tmp/npm-cache'

// Report a GitHub check for one gate: "in progress" at the start, then success or failure.
// (Outside a GitHub multibranch job, publishChecks only logs a warning and does nothing.)
def gate(String name, Closure body) {
    def check = "Jenkins: ${name}"
    publishChecks name: check, status: 'IN_PROGRESS', title: "${name} running"
    try {
        body()
        publishChecks name: check, conclusion: 'SUCCESS', title: "${name} passed"
    } catch (err) {
        publishChecks name: check, conclusion: 'FAILURE', title: "${name} failed",
                      summary: "See the Jenkins log: ${env.BUILD_URL}console"
        throw err
    }
}

pipeline {
    agent any

    options {
        // 60, not 30: a security run adds the stack tests (Security Stack has its own 30-minute limit)
        timeout(time: 60, unit: 'MINUTES')
        timestamps()
        // On a PR branch, a new commit cancels the old, now useless, build.
        // On master, builds WAIT instead: aborting a deploy halfway (e.g. during a migration)
        // is worse than deploying a little later. One deploy at a time, in merge order.
        disableConcurrentBuilds(abortPrevious: env.BRANCH_NAME != 'master')
        // master keeps more history: it is the audit trail of what went to production
        buildDiscarder(logRotator(numToKeepStr: env.BRANCH_NAME == 'master' ? '100' : '20'))
    }

    parameters {
        string(name: 'ROLLBACK_TO', defaultValue: '', trim: true,
               description: 'Leave EMPTY for a normal build. To roll back production (master only): ' +
                            '"previous" or an image tag such as sha-1a2b3c4 (see the build names on master).')
        booleanParam(name: 'RUN_SECURITY_STACK', defaultValue: false,
                     description: 'Run the security stack tests (tests/Stack, ~20 min on the PoC host) after Test. ' +
                                  'A security run never packages or deploys, also on master.')
    }

    // Nightly security run on master only, at 02:00 Jakarta time (H = Jenkins picks the minute).
    // Takes effect after master has been built once with this Jenkinsfile.
    triggers {
        cron(env.BRANCH_NAME == 'master' ? 'TZ=Asia/Jakarta\nH 2 * * *' : '')
    }

    stages {
        // 1. BUILD: can the dependencies be installed and the frontend compiled?
        //    If this fails, Lint and Test are skipped.
        stage('Build') {
            when { not { expression { isRollback() } } }
            steps {
                script {
                    gate('Build') {
                        ciImage = docker.build('course-registrations-ci', '-f docker/ci/Dockerfile docker/ci')
                        ciImage.inside(CACHE_ARGS) {
                            sh 'composer validate --strict --no-check-publish'
                            sh 'composer install --no-interaction --prefer-dist --no-progress'
                            sh 'npm ci'
                            sh 'npm run build'
                        }
                    }
                }
            }
        }

        // Lint and Test run one after the other. The PoC Jenkins host has 1 CPU and ~4 GB RAM:
        // in parallel, PHPStan + MySQL + Pest ran it out of memory. On a bigger agent they could
        // go back into a `parallel { }` block, since both only read the workspace prepared by Build.

        // 2. LINT: static checks, the code is read but not run
        stage('Lint') {
            when { not { expression { isRollback() } } }
            steps {
                script {
                    gate('Lint') {
                        ciImage.inside(CACHE_ARGS) {
                            sh 'vendor/bin/pint --test'
                            sh 'vendor/bin/phpstan analyse --no-progress'
                        }
                    }
                }
            }
        }

        // 3. TEST: run the Pest test suite against a real, throw-away MySQL
        stage('Test') {
            when { not { expression { isRollback() } } }
            steps {
                script {
                    gate('Test') {
                        // Dummy CI-only credentials (not secrets): the container is deleted after the stage
                        def mysqlArgs = [
                            '-e MYSQL_DATABASE=course_registrations_testing', // same name as phpunit.xml
                            '-e MYSQL_USER=ci',
                            '-e MYSQL_PASSWORD=ci',
                            '-e MYSQL_ROOT_PASSWORD=root',
                            '--health-cmd="mysqladmin ping -h 127.0.0.1 -uroot -proot --silent"',
                            '--health-interval=2s',
                        ].join(' ')

                        docker.image('mysql:8.4').withRun(mysqlArgs) { db ->   // same version as compose.yaml
                            // Wait until MySQL answers, so tests don't start too early
                            withEnv(["DB_CID=${db.id}"]) {
                                sh '''
                                    for i in $(seq 1 60); do
                                      [ "$(docker inspect -f '{{.State.Health.Status}}' "$DB_CID")" = healthy ] && exit 0
                                      sleep 2
                                    done
                                    echo "MySQL did not become healthy"; docker logs --tail 30 "$DB_CID"; exit 1
                                '''
                            }

                            // --link makes the MySQL container reachable as host "mysql"
                            ciImage.inside("${CACHE_ARGS} --link ${db.id}:mysql") {
                                withEnv(['DB_CONNECTION=mysql', 'DB_HOST=mysql', 'DB_PORT=3306',
                                         'DB_USERNAME=ci', 'DB_PASSWORD=ci']) {
                                    sh 'cp .env.example .env && php artisan key:generate'
                                    // JUnit XML: Jenkins shows every test case (incl. TC01-TC03) and its history
                                    sh 'php artisan test --log-junit reports/pest-junit.xml'
                                }
                            }
                        }
                    }
                }
            }
            post {
                always {
                    junit testResults: 'reports/pest-junit.xml', allowEmptyResults: true
                }
            }
        }

        // 4. SECURITY STACK (tier 2 of the OWASP test suite): the TC02/TC03 cases Pest cannot run,
        //    because they need real parallel requests, real cookies, nginx, or stopping MySQL.
        //    Slow, timing-based and destructive, so it runs nightly or on demand: not on every PR,
        //    and not as a gate before Deploy (the PoC host has 1 CPU and also runs production).
        //    Reuses the workspace of Build/Test: vendor/, public/build and .env (with APP_KEY).
        stage('Security Stack') {
            when { expression { isSecurityRun() } }
            options { timeout(time: 30, unit: 'MINUTES') }
            steps {
                script {
                    // Two executors can run two stacks at once: give each its own ports and project.
                    def slot = (env.EXECUTOR_NUMBER ?: '0') as int
                    withEnv(["COMPOSE_PROJECT_NAME=secstack-${slot}",
                             "APP_PORT=${8100 + slot}",
                             "FORWARD_DB_PORT=${3400 + slot}",
                             // The stack's ports are published on the dind daemon (service "docker"),
                             // not on the Jenkins container, so localhost would not reach nginx
                             "BASE_URL=http://docker:${8100 + slot}",
                             // run-all.sh would stop the stack WITHOUT -v; post{} collects the logs,
                             // then removes it with its database volume
                             'KEEP_STACK=1']) {
                        gate('Security Stack') {
                            sh '''
                                set -o pipefail
                                test -f .env || { echo ".env missing: the Test stage creates it"; exit 2; }
                                # Leftovers of an aborted run with the same project name
                                docker compose -f compose.yaml -f tests/Stack/compose.stack.yaml down -v --remove-orphans >/dev/null 2>&1 || true
                                tests/Stack/run-all.sh 2>&1 | tee stack.log
                            '''
                        }
                    }
                }
            }
            post {
                always {
                    script {
                        def slot = (env.EXECUTOR_NUMBER ?: '0') as int
                        withEnv(["COMPOSE_PROJECT_NAME=secstack-${slot}", "APP_PORT=${8100 + slot}",
                                 "FORWARD_DB_PORT=${3400 + slot}"]) {
                            sh '''
                                COMPOSE="docker compose -f compose.yaml -f tests/Stack/compose.stack.yaml"
                                $COMPOSE logs --no-color > stack-compose.log 2>&1 || true
                                $COMPOSE down -v --remove-orphans >/dev/null 2>&1 || true
                                # The app container chowned storage/ and bootstrap/cache to www-data.
                                # Give them back to Jenkins, or cleanWs cannot delete them.
                                # (nginx:1.29-alpine is already on the build daemon: the stack uses it)
                                docker run --rm -u 0 -v "$WORKSPACE:$WORKSPACE" nginx:1.29-alpine \
                                    chown -R "$(id -u):$(id -g)" "$WORKSPACE/storage" "$WORKSPACE/bootstrap/cache" || true
                            '''
                        }
                    }
                    archiveArtifacts artifacts: 'stack.log, stack-compose.log, storage/logs/*.log',
                                     allowEmptyArchive: true
                }
            }
        }

        // ---------------------------------------------------------------- CD (master only)

        // 5. PACKAGE: build the production images ONCE, tag them with the commit, push them.
        //    The tag is the version: Deploy and any later Rollback use exactly these images.
        stage('Package') {
            when {
                branch 'master'
                not { expression { isRollback() } }
                not { expression { isSecurityRun() } }   // the nightly/manual security run never deploys
            }
            steps {
                script {
                    gate('Package') {
                        env.IMAGE_TAG = "sha-${env.GIT_COMMIT.take(7)}"
                        docker.withRegistry('https://ghcr.io', 'registry-creds') {
                            ['app', 'web'].each { target ->
                                def image = docker.build("${REGISTRY}/course-registrations-${target}:${env.IMAGE_TAG}",
                                    "--target ${target} --build-arg GIT_COMMIT=${env.GIT_COMMIT} -f docker/prod/Dockerfile .")
                                image.push()
                            }
                        }
                        // The pushed images are in the registry now. Keep only this version on the
                        // build daemon (as layer cache for the next build), remove older sha-* tags.
                        sh '''
                            docker image ls --format '{{.Repository}}:{{.Tag}}' \
                              | grep -E '/course-registrations-(app|web):sha-' | grep -vF ":$IMAGE_TAG" \
                              | xargs -r docker image rm >/dev/null || true
                        '''
                        currentBuild.displayName = "#${env.BUILD_NUMBER} ${env.IMAGE_TAG}"
                    }
                }
            }
        }

        // 6. DEPLOY: copy the deploy files to the server, then let deploy.sh do
        //    backup -> migrate -> switch -> health check (auto-rollback to the old image if unhealthy)
        stage('Deploy') {
            when {
                branch 'master'
                not { expression { isRollback() } }
                not { expression { isSecurityRun() } }   // the nightly/manual security run never deploys
            }
            steps {
                script {
                    gate('Deploy') {
                        sshagent(credentials: ['prod-ssh']) {
                            // No scp in the Jenkins image: stream the two files through ssh
                            sh '''
                                tar -C deploy -cf - compose.prod.yaml deploy.sh \
                                  | ssh -o StrictHostKeyChecking=accept-new "$PROD_USER@$PROD_HOST" "tar -C $PROD_DIR -xf -"
                            '''
                        }
                        onProd("DEPLOY_USER=jenkins-${env.BUILD_NUMBER} ${env.PROD_DIR}/deploy.sh deploy ${env.IMAGE_TAG}")
                        currentBuild.description = "deployed ${env.IMAGE_TAG} to production"
                    }
                }
            }
        }

        // ROLLBACK: no build, no tests, no migrations. Switch production back to an image that
        // already exists in the registry. The database stays as it is (expand -> contract).
        stage('Rollback') {
            when { expression { isRollback() } }
            steps {
                script {
                    def target = params.ROLLBACK_TO
                    if (!(target ==~ /previous|sha-[0-9a-f]{7,40}/)) {
                        error "ROLLBACK_TO must be 'previous' or a tag like sha-1a2b3c4, got '${target}'"
                    }
                    def who = currentBuild.getBuildCauses('hudson.model.Cause$UserIdCause')[0]?.userId ?: 'unknown'
                    currentBuild.displayName = "#${env.BUILD_NUMBER} ROLLBACK -> ${target}"
                    onProd("DEPLOY_USER=${who} ${env.PROD_DIR}/deploy.sh rollback ${target}")
                    onProd("${env.PROD_DIR}/deploy.sh status")
                    currentBuild.description = "rollback to ${target} by ${who}"
                }
            }
        }
    }

    post {
        always {
            // Free the disk of the build daemon (Docker-in-Docker, shared by every build):
            // dangling layers (each build replaces the CI image) and build cache unused for 3 days.
            // The Composer/npm caches live in named volumes, so they are not touched.
            sh '''
                docker image prune -f >/dev/null || true
                docker builder prune -f --filter until=72h >/dev/null || true
            '''
            cleanWs()
        }
    }
}

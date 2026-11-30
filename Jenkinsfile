// CI pipeline (week 1) for Jenkins: Build -> Lint + Test
// The same gates as .github/workflows/ci.yml, so both can run side by side during the migration.
//
// Each stage reports its own GitHub check ("Jenkins: Build", "Jenkins: Lint", "Jenkins: Test").
// That shows which gate failed, and the ruleset can require each one.
// Every step runs inside the CI image (docker/ci/Dockerfile), never directly on the Jenkins server.

def ciImage  // built once in Build, reused by Lint and Test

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
        timeout(time: 30, unit: 'MINUTES')
        timestamps()
        // A new commit on the same branch/PR cancels the old, now useless, build
        disableConcurrentBuilds(abortPrevious: true)
        buildDiscarder(logRotator(numToKeepStr: '20'))
    }

    stages {
        // 1. BUILD: can the dependencies be installed and the frontend compiled?
        //    If this fails, Lint and Test are skipped.
        stage('Build') {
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
                                    sh 'php artisan test'
                                }
                            }
                        }
                    }
                }
            }
        }
    }

    post {
        // Free the disk: the caches live in Docker volumes, not in the workspace
        always { cleanWs() }
    }
}

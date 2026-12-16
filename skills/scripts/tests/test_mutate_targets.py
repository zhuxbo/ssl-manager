from __future__ import annotations

import os
import re
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[3]
SCRIPT = ROOT / "backend" / "scripts" / "test-mutate.sh"


# 包装脚本读取 Docker CPU 数、确认一次性 MySQL 仍在运行且无 OOM kill。
FAKE_DOCKER_RESOURCE_PROBES = (
    'if [ "$1" = "info" ]; then echo 10; exit 0; fi\n'
    'if [ "$1" = "inspect" ] && [ "$2" = "-f" ]; then echo true; exit 0; fi\n'
    'if [ "$1" = "exec" ] && [ "$3" = "awk" ]; then echo 0; exit 0; fi\n'
)


class MutateTargetsTest(unittest.TestCase):
    def run_dry(
        self,
        target_classes: str | None = None,
        *,
        target_paths: str | None = None,
        check: bool = True,
    ) -> subprocess.CompletedProcess[str]:
        env = os.environ.copy()
        env["MUTATE_DRY_RUN"] = "1"
        if target_classes is not None:
            env["MUTATE_TARGET_CLASSES"] = target_classes
        if target_paths is not None:
            env["MUTATE_TARGET_PATHS"] = target_paths

        return subprocess.run(
            ["bash", str(SCRIPT)],
            cwd=ROOT,
            env=env,
            check=check,
            capture_output=True,
            text=True,
        )

    def mutation_classes(self, result: subprocess.CompletedProcess[str]) -> list[str]:
        filter_line = next(
            line
            for line in result.stdout.splitlines()
            if line.startswith("Mutation class filter: ")
        )
        return filter_line.removeprefix("Mutation class filter: ").split(",")

    def mutation_paths(self, result: subprocess.CompletedProcess[str]) -> list[str]:
        filter_line = next(
            line
            for line in result.stdout.splitlines()
            if line.startswith("Mutation path filter: ")
        )
        return filter_line.removeprefix("Mutation path filter: ").split(",")

    def test_default_run_targets_all_six_core_classes(self) -> None:
        result = self.run_dry()
        self.assertEqual(
            self.mutation_classes(result),
            [
                "App\\Models\\Fund",
                "App\\Models\\Transaction",
                "App\\Services\\Acme\\Action",
                "App\\Services\\Order\\Action",
                "App\\Services\\Order\\AutoRenewService",
                "App\\Services\\FundAudit\\FundInvariants",
            ],
        )
        self.assertEqual(
            self.mutation_paths(result),
            [
                "app/Models/Fund.php",
                "app/Models/Transaction.php",
                "app/Services/Acme/Action.php",
                "app/Services/Order/Action.php",
                "app/Services/Order/AutoRenewService.php",
                "app/Services/FundAudit/FundInvariants.php",
            ],
        )

    def test_explicit_targets_replace_full_default_set(self) -> None:
        result = self.run_dry(
            " App\\Services\\Order\\Traits\\ActionFileTrait, "
            "App\\Services\\Plugin\\PluginManager ",
            target_paths=(
                " app/Services/Order/Traits/ActionFileTrait.php,"
                "app/Services/Plugin/PluginManager.php "
            ),
        )

        self.assertEqual(
            self.mutation_classes(result),
            [
                "App\\Services\\Order\\Traits\\ActionFileTrait",
                "App\\Services\\Plugin\\PluginManager",
            ],
        )
        self.assertEqual(
            self.mutation_paths(result),
            [
                "app/Services/Order/Traits/ActionFileTrait.php",
                "app/Services/Plugin/PluginManager.php",
            ],
        )

        script = SCRIPT.read_text()
        self.assertEqual(script.count('--class="$MUTATE_CLASS_FILTER"'), 1)
        self.assertEqual(script.count('--path="$MUTATE_PATH_FILTER"'), 1)
        self.assertNotIn("MUTATE_CLASS_ARGS", script)
        self.assertNotIn(
            'PCOV_INI="${PHP_INI_DIR:-/usr/local/etc/php}/conf.d/',
            script,
        )

    def test_pcov_is_scoped_to_coverage_baseline_not_mutant_children(self) -> None:
        script = SCRIPT.read_text(encoding="utf-8")

        # 写进 PHP_INI_SCAN_DIR 会被每个 mutant 子进程继承并拖慢全部测试。
        self.assertNotIn("PHP_INI_SCAN_DIR=", script)
        self.assertIn("-d pcov.enabled=1", script)
        self.assertIn('PEST_LAUNCHER=(env "PHP_BINARY=$COVERAGE_PHP" "$COVERAGE_PHP")', script)
        self.assertIn('"${PEST_LAUNCHER[@]}" ./vendor/bin/pest --mutate', script)

    def test_timeout_floor_is_injected_without_sleep_or_processes_passthrough(self) -> None:
        script = SCRIPT.read_text(encoding="utf-8")
        prepend = ROOT / "backend" / "scripts" / "mutation-timeout-floor.php"

        self.assertTrue(prepend.is_file())
        self.assertIn("MUTATE_TIMEOUT_FLOOR_SECONDS=90", script)
        self.assertIn('-d "auto_prepend_file=$TIMEOUT_FLOOR_PREPEND"', script)
        # --processes 会被 Pest 原样转给串行 mutant 子进程，导致其失败并被误计为击杀。
        self.assertNotRegex(script, r"--processes=\$")
        self.assertIn('export OMP_NUM_THREADS="$MUTATE_PROCESSES"', script)
        floor = prepend.read_text(encoding="utf-8")
        self.assertIn("TelemetryRepository", floor)
        self.assertIn("max($this->measured, $this->floor)", floor)
        self.assertIn("MUTATION_TIMEOUT_FLOOR floor=%d", floor)

    def test_formal_runs_verify_and_reuse_clean_test_databases(self) -> None:
        script = SCRIPT.read_text(encoding="utf-8")
        wrapper = (
            ROOT / "skills" / "scripts" / "run-isolated-mutation.sh"
        ).read_text(encoding="utf-8")
        reuse = (ROOT / "backend" / "scripts" / "mutation-db-reuse.php").read_text(
            encoding="utf-8"
        )

        self.assertIn('root.set("bootstrap", "scripts/mutation-db-reuse.php")', wrapper)
        self.assertIn('-e "MUTATE_DB_REUSE=${MUTATION_FORMAL_SCOPE:-0}"', wrapper)
        reference = script.index("php scripts/mutation-db-reuse.php reference phpunit.xml")
        reset = script.index(': >"$MUTATE_DB_REUSE_DIR/decisions.log"')
        pest = script.index('"${PEST_LAUNCHER[@]}" ./vendor/bin/pest --mutate')
        summary = script.index("php scripts/mutation-db-reuse.php summary")
        self.assertLess(reference, reset)
        self.assertLess(reset, pest)
        self.assertLess(pest, summary)
        # 只有结构、精确行数、内容校验和与自增值全部一致才跳过迁移。
        for required in [
            "information_schema_stats_expiry = 0",
            "CHECKSUM TABLE",
            "COUNT(*)",
            "SHOW CREATE TABLE",
            "AUTO_INCREMENT",
            "RefreshDatabaseState::$migrated = true;",
            "getenv('PEST_MUTATION_TESTING') === false",
            "'_test_'.$token",
            "Artisan::call('migrate:fresh', $options)",
            "'--drop-views' => false, '--drop-types' => false, '--seed' => false",
        ]:
            self.assertIn(required, reuse)
        migrated = reuse.index("RefreshDatabaseState::$migrated = true;")
        self.assertLess(reuse.index("if ($differences === [])"), migrated)

    def test_oom_kill_during_mutation_invalidates_the_run(self) -> None:
        script = SCRIPT.read_text(encoding="utf-8")
        wrapper = (
            ROOT / "skills" / "scripts" / "run-isolated-mutation.sh"
        ).read_text(encoding="utf-8")

        self.assertIn("/sys/fs/cgroup/memory.events", script)
        before = script.index('OOM_KILLS_BEFORE="$(read_oom_kills)"')
        pest = script.index('"${PEST_LAUNCHER[@]}" ./vendor/bin/pest --mutate')
        after = script.index('OOM_KILLS_AFTER="$(read_oom_kills)"')
        self.assertLess(before, pest)
        self.assertLess(pest, after)
        self.assertIn("{{.State.Running}}", wrapper)
        self.assertIn("/sys/fs/cgroup/memory.events", wrapper)

    def test_pcov_probe_does_not_use_quiet_grep_with_pipefail(self) -> None:
        script = SCRIPT.read_text(encoding="utf-8")

        self.assertIn("set -euo pipefail", script)
        self.assertIn("php -m | grep -iE '^pcov$' >/dev/null", script)
        self.assertNotRegex(script, r"php -m\s*\|\s*grep\s+[^\n]*-q")

    def test_invalid_explicit_target_is_rejected(self) -> None:
        result = self.run_dry("not-a-fqcn", check=False)

        self.assertEqual(2, result.returncode)
        self.assertIn("无效 mutation class", result.stderr)

    def test_class_and_path_counts_must_match(self) -> None:
        result = self.run_dry(
            "App\\Models\\Fund,App\\Models\\Transaction",
            target_paths="app/Models/Fund.php",
            check=False,
        )

        self.assertEqual(2, result.returncode)
        self.assertIn("mutation class 与 path 数量不一致", result.stderr)

    def test_isolated_wrapper_does_not_forward_threshold_or_dry_run_ambient(self) -> None:
        wrapper = (
            ROOT / "skills" / "scripts" / "run-isolated-mutation.sh"
        ).read_text(encoding="utf-8")
        self.assertIn("-e MUTATE_MIN_MSI=0", wrapper)
        self.assertNotIn(
            "MUTATE_MIN_MSI=${MUTATE_MIN_MSI",
            wrapper,
        )
        self.assertNotIn('MUTATE_DRY_RUN=${MUTATE_DRY_RUN', wrapper)
        self.assertIn(
            '-e "MUTATE_TARGET_CLASSES=${MUTATE_TARGET_CLASSES:-}"',
            wrapper,
        )
        self.assertIn(
            '-e "MUTATE_TARGET_PATHS=${MUTATE_TARGET_PATHS:-}"',
            wrapper,
        )
        self.assertIn('-e "MUTATE_DRY_RUN=$DRY_RUN"', wrapper)
        self.assertIn('-v "$APP_VOLUME_NAME:/var/www"', wrapper)
        self.assertIn('-v "$PLUGINS_VOLUME_NAME:/var/plugins"', wrapper)
        self.assertIn('-v "$BACKEND_SNAPSHOT:/source:ro"', wrapper)
        self.assertIn('-v "$PROJECT_ROOT/backend/vendor:/source-vendor:ro"', wrapper)
        self.assertIn('-v "$PLUGINS_SNAPSHOT:/source-plugins:ro"', wrapper)
        self.assertIn('docker volume create "$APP_VOLUME_NAME"', wrapper)
        self.assertIn('docker volume create "$PLUGINS_VOLUME_NAME"', wrapper)
        self.assertIn('docker_args+=(mutation-app)', wrapper)
        self.assertNotIn('-v "$PROJECT_ROOT/plugins:/var/plugins:ro"', wrapper)
        self.assertIn('-e "DB_HOST=$DB_CONTAINER_NAME"', wrapper)
        self.assertIn('-e DB_DATABASE=ssl_manager_test', wrapper)
        self.assertIn("-e APP_KEY=base64:AAAAAAAA", wrapper)
        self.assertIn("-e JWT_SECRET=ssl-manager-mutation-testing-only-", wrapper)
        self.assertIn("--exclude '/.env'", wrapper)
        self.assertIn("--exclude '/.env.*'", wrapper)
        self.assertIn("--exclude 'auth.json'", wrapper)
        self.assertIn(
            "mkdir -p storage/framework/views\nphp artisan migrate --force --no-interaction",
            wrapper,
        )
        self.assertNotIn("MutationTimeoutBudgetTest.php", wrapper)
        self.assertNotIn("sleep(90)", wrapper)
        self.assertIn('-e "MUTATE_PROCESSES=$MUTATION_APP_CPUS"', wrapper)
        self.assertIn(
            "--testsuite=MutationScope --profile",
            wrapper,
        )
        self.assertIn("-e COLUMNS=200", wrapper)

    def test_mutation_mysql_is_profiled_tmpfs_and_keeps_database_semantics(self) -> None:
        compose = (ROOT / "compose.yaml").read_text(encoding="utf-8")
        service = compose.split("  mutation-mysql:\n", 1)[1].split(
            "\n  redis:\n",
            1,
        )[0]

        self.assertIn('profiles: ["tools"]', service)
        self.assertIn("/var/lib/mysql:size=1g,mode=1777", service)
        self.assertIn("--skip-log-bin", service)
        self.assertIn("--innodb-flush-log-at-trx-commit=2", service)
        self.assertIn("--innodb-doublewrite=OFF", service)
        self.assertNotIn("--skip-innodb", service)
        self.assertNotIn("--foreign-key-checks=0", service)
        self.assertIn("cpus: ${MUTATION_MYSQL_CPUS:-6}", service)
        self.assertIn("mem_limit:", service)

    def test_mutation_app_uses_native_volumes_and_tmpfs_hot_paths(self) -> None:
        compose = (ROOT / "compose.yaml").read_text(encoding="utf-8")
        service = compose.split("  mutation-app:\n", 1)[1].split(
            "\n  redis:\n",
            1,
        )[0]

        self.assertIn('profiles: ["tools"]', service)
        self.assertIn("read_only: true", service)
        self.assertIn("cpus: ${MUTATION_APP_CPUS:-6}", service)
        self.assertIn("mem_limit:", service)
        for mount in [
            "/tmp:size=256m",
            "/var/backups:size=1g",
            "/var/www/bootstrap/cache:size=64m",
            "/var/www/storage:size=1g",
            "/var/www/vendor/pestphp/pest/.temp:size=256m",
            "/var/www/vendor/pestphp/pest-plugin-mutate/.temp/mutations:size=1g",
        ]:
            self.assertIn(mount, service)
        self.assertNotIn("/var/www/storage/framework/", service)

    def test_isolated_wrapper_starts_waits_for_and_cleans_mutation_mysql(self) -> None:
        wrapper = (
            ROOT / "skills" / "scripts" / "run-isolated-mutation.sh"
        ).read_text(encoding="utf-8")

        start_position = wrapper.index('mutation-mysql >/dev/null')
        seed_position = wrapper.index('cp -a /source/. /native-app/')
        ready_position = wrapper.index('mysqladmin ping', start_position)
        app_position = wrapper.index('docker_args=(', ready_position)
        cleanup_position = wrapper.index(
            'remove_and_confirm_container "$DB_CONTAINER_NAME"',
        )

        self.assertLess(start_position, seed_position)
        self.assertLess(seed_position, ready_position)
        self.assertLess(ready_position, app_position)
        self.assertLess(cleanup_position, start_position)

    def test_isolated_workspace_preserves_tracked_storage_gitignores(self) -> None:
        with tempfile.TemporaryDirectory() as temp_dir:
            fake_docker = Path(temp_dir) / "docker"
            fake_docker.write_text(
                "#!/bin/sh\n"
                + FAKE_DOCKER_RESOURCE_PROBES
                + 'if [ "$1" = "inspect" ]; then\n'
                '    echo "Error: No such object: $2" >&2\n'
                "    exit 1\n"
                "fi\n"
                'if [ "$1" = "volume" ] && [ "$2" = "inspect" ]; then\n'
                '    echo "Error: No such volume: $3" >&2\n'
                "    exit 1\n"
                "fi\n"
                "exit 0\n",
                encoding="utf-8",
            )
            fake_docker.chmod(0o755)
            env = os.environ.copy()
            env["PATH"] = f"{temp_dir}:{env['PATH']}"
            env["MUTATION_KEEP_WORKSPACE"] = "1"

            result = subprocess.run(
                [
                    "bash",
                    str(ROOT / "skills/scripts/run-isolated-mutation.sh"),
                    "--dry-run",
                ],
                cwd=ROOT,
                env=env,
                check=True,
                capture_output=True,
                text=True,
            )

            match = re.search(
                r"Mutation workspace retained: (.+)",
                result.stderr,
            )
            self.assertIsNotNone(match, result.stderr)
            workspace = Path(match.group(1))
            self.addCleanup(shutil.rmtree, workspace, True)

            self.assertEqual(
                (
                    workspace
                    / "backend/storage/framework/views/.gitignore"
                ).read_text(encoding="utf-8"),
                "*\n!.gitignore\n",
            )
            self.assertTrue(
                (workspace / "pest-mutate-temp/mutations").is_dir()
            )
            self.assertFalse((workspace / "backend/.env").exists())
            self.assertTrue((workspace / "backend/.env.example").is_file())

    def test_isolated_wrapper_mounts_mutation_plugin_temp_writable(self) -> None:
        cache_root = ROOT / ".superpowers" / "mutation-pest-cache"
        cache_root.mkdir(parents=True, exist_ok=True)
        with (
            tempfile.TemporaryDirectory() as temp_dir,
            tempfile.TemporaryDirectory(dir=cache_root) as cache_temp_dir,
        ):
            fake_docker = Path(temp_dir) / "docker"
            docker_args_log = Path(temp_dir) / "docker-args.log"
            fake_docker.write_text(
                "#!/bin/sh\n"
                'printf "%s\\n" "$@" >> "$DOCKER_ARGS_LOG"\n'
                + FAKE_DOCKER_RESOURCE_PROBES
                + 'if [ "$1" = "inspect" ]; then\n'
                '    echo "Error: No such object: $2" >&2\n'
                "    exit 1\n"
                "fi\n"
                'if [ "$1" = "volume" ] && [ "$2" = "inspect" ]; then\n'
                '    echo "Error: No such volume: $3" >&2\n'
                "    exit 1\n"
                "fi\n"
                "exit 0\n",
                encoding="utf-8",
            )
            fake_docker.chmod(0o755)
            env = os.environ.copy()
            env["PATH"] = f"{temp_dir}:{env['PATH']}"
            env["DOCKER_ARGS_LOG"] = str(docker_args_log)
            persistent_cache = Path(cache_temp_dir) / "pest-mutate-cache"
            env["MUTATION_PEST_CACHE_DIR"] = str(persistent_cache)

            subprocess.run(
                [
                    "bash",
                    str(ROOT / "skills/scripts/run-isolated-mutation.sh"),
                    "--dry-run",
                ],
                cwd=ROOT,
                env=env,
                check=True,
                capture_output=True,
                text=True,
            )

            docker_args = docker_args_log.read_text(encoding="utf-8")
            self.assertRegex(
                docker_args,
                re.compile(
                    re.escape(str(persistent_cache))
                    + r":/var/www/vendor/pestphp/"
                    r"pest-plugin-mutate/\.temp/pest-mutate-cache"
                ),
            )
            self.assertIn("mutation-app", docker_args)
            self.assertIn("MUTATE_PROCESSES=8\n", docker_args)
            self.assertNotRegex(
                docker_args,
                re.compile(r"/pest-temp:/var/www/vendor/pestphp/pest/\.temp"),
            )
            self.assertEqual(
                0o700,
                persistent_cache.stat().st_mode & 0o777,
            )

    def test_isolated_wrapper_rejects_persistent_cache_outside_project(self) -> None:
        with tempfile.TemporaryDirectory() as temp_dir:
            env = os.environ.copy()
            env["MUTATION_PEST_CACHE_DIR"] = str(Path(temp_dir) / "cache")

            result = subprocess.run(
                [
                    "bash",
                    str(ROOT / "skills/scripts/run-isolated-mutation.sh"),
                    "--dry-run",
                ],
                cwd=ROOT,
                env=env,
                check=False,
                capture_output=True,
                text=True,
            )

        self.assertEqual(2, result.returncode)
        self.assertIn("必须位于项目", result.stderr)

    def test_isolated_wrapper_waits_for_docker_client_before_removing_container(
        self,
    ) -> None:
        wrapper = (
            ROOT / "skills" / "scripts" / "run-isolated-mutation.sh"
        ).read_text(encoding="utf-8")
        kill_position = wrapper.index('kill "$DOCKER_CLIENT_PID"')
        wait_position = wrapper.index('wait "$DOCKER_CLIENT_PID"', kill_position)
        remove_position = wrapper.index(
            'remove_and_confirm_container "$CONTAINER_NAME"',
            wait_position,
        )

        self.assertLess(kill_position, wait_position)
        self.assertLess(wait_position, remove_position)


if __name__ == "__main__":
    unittest.main()

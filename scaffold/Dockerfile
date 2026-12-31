# Minimal PHP + Swoole for Semitexa (project is mounted at runtime)
#
# PCOV is installed but DISABLED by default (zz-pcov.ini). Coverage is opt-in:
#   php -d pcov.enabled=1 vendor/bin/phpunit <paths> --coverage-text
#
# PCOV rather than Xdebug deliberately: Xdebug is known to conflict with Swoole
# coroutines, which is this framework's entire runtime, and PCOV is far cheaper on
# a large suite. Enabled by default it would make every ordinary test run pay for
# coverage nobody asked for.
#
# pcov.directory is the COLLECTION BOUNDARY and it is the setting that matters:
# left empty, PCOV records nothing and a run completes cleanly reporting 0.00% over
# thousands of classes, with no error and no warning. Isolated by measurement -
# with the directory set, coverage works even at the default initial.files=64;
# with it empty, no value of initial.files helps.
#
# pcov.initial.files only sizes PCOV's internal table up front, so a large suite
# does not reallocate while collecting. It has no effect on WHAT is covered.
#
# vendor/ and tests are excluded so the table is not filled with files no coverage
# report is about.
# An exact patch, not php:8.4-cli-alpine: a floating tag is pulled once and an
# image built from it never takes a PHP security release (tk-images-never-take-
# security-releases). A release that moves this line is what a project rebuilds on.
#
# Two images come out of this file. The stage `cli` is the full one, for
# commands and the worker, and what a build without a target gives. The stage
# `http`, at the end, is for the site alone.
FROM php:8.4.28-cli-alpine AS cli

# Install Composer from official image (multi-stage, no extra dependencies)
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

ARG IMAGICK_VERSION=3.8.1

# Swoole at the version the HTTP client was tested on. Unpinned, a rebuild on
# 2026-10-29 took 6.2.4, whose curl hook inflates a gzip answer in memory
# before the client's write callback sees it: the decompression-bomb cap
# stopped nothing. Since then CurlHttpClient turns the hook's body_decompression
# off (core#195), and 6.2.5 passes CurlHttpClientCoroutineTest with it and fails
# without it. Raise it only with that test green on the new version (ultimate's
# SwoolePinnedTest holds the number).
ARG SWOOLE_VERSION=6.2.5

# bash, on an image whose default shell is BusyBox ash: semitexa/update ships
# its deploy tooling as bash scripts (tools/run-auto-deploy-systemd.sh and its
# installer both declare `#!/usr/bin/env bash`), and the suite that covers them
# runs in this image. Without it those tests fail as `sh: bash: not found`,
# which reads like a broken test rather than a missing package.
# zlib-dev is what makes Swoole compress anything at all. config.m4 detects zlib
# with AC_CHECK_LIB(z, gzgets) — no flag to enable it, and no error when the
# header is missing — and SW_HAVE_COMPRESSION is defined only if zlib, brotli or
# zstd is present. The other two are switched off on the configure line below on
# purpose, so without this package the extension is built with every compression
# path compiled out, and `http_compression` (which the Server constructor turns
# ON by default) is accepted and silently inert.
#
# MEASURED in the framework workspace before it was added: GET / returned 284290
# bytes with no Content-Encoding however the client asked, against 52655 with it.
# Nothing reported a problem, because there was nothing to report — the setting
# was accepted and the code was not there.
#
# openssh-client: `update:packages:bootstrap-remote` runs here (bin/semitexa
# passes commands into this container) and needs ssh and scp; without them it
# stopped at "Missing local prerequisites: ssh, scp" in every installed project.
#
# session.upload_progress off: the server is Swoole (the cli SAPI), which
# parses uploads itself and never reaches PHP's upload-progress hook, and
# Semitexa does not use ext/session. Off anyway, so a project that ever runs
# this image's PHP under another SAPI does not carry that surface.
#
# nss_wrapper: the container runs as the host user's uid, which has no
# account here unless it is 1000, and ssh refuses to run for a uid with no
# account. bootstrap-remote names it in a passwd file of its own, read through
# nss_wrapper; /etc/passwd stays read-only, as a writable one turns any file
# write in the app into a new account.
#
# pecl_fetch: the download is the one step of this layer that fails for no
# reason of ours. On 2026-11-18 the stack smoke failed twice in a row on
# "unable to unpack /tmp/pear/download/swoole-6.2.5.tgz" and the next run
# fetched the same archive fine; a first install builds this image, so it
# failed the same way. Only the download is tried again (3 tries, 5 s then
# 10 s apart): an archive counts when it is the one file fetched and it
# unpacks, a bad one is removed before the next try, and after the last try
# the build fails as before. The install and the compile run once, from the
# local archive, so a failed compile is never retried into a half-installed
# extension. Versions are the ones named here, as before.
RUN pecl_fetch() { \
        _spec="$1"; _dir="/tmp/pecl-fetch/$_spec.d"; _try=1; \
        while :; do \
            rm -rf "$_dir" "/tmp/pecl-fetch/$_spec.tgz"; \
            mkdir -p "$_dir"; \
            if (cd "$_dir" && pecl download "$_spec" >&2) \
                && _tgz="$(ls "$_dir"/*.tgz 2>/dev/null)" \
                && [ -f "$_tgz" ] \
                && tar -tzf "$_tgz" >/dev/null 2>&1 \
                && mv "$_tgz" "/tmp/pecl-fetch/$_spec.tgz"; then \
                rm -rf "$_dir"; \
                return 0; \
            fi; \
            if [ "$_try" -ge 3 ]; then break; fi; \
            echo "pecl_fetch: $_spec: try $_try of 3 gave no usable archive, trying again" >&2; \
            sleep "$((_try * 5))"; \
            _try="$((_try + 1))"; \
        done; \
        rm -rf "$_dir"; \
        echo "pecl_fetch: $_spec: no usable archive after 3 tries" >&2; \
        return 1; \
    } \
    && apk add --no-cache autoconf g++ make linux-headers openssl-dev zlib-dev git unzip imagemagick-dev imagemagick-webp imagemagick-jpeg imagemagick-heic bash openssh-client nss_wrapper \
    && docker-php-ext-install pdo pdo_mysql sockets \
    && pecl_fetch swoole-"${SWOOLE_VERSION}" \
    && pecl install --nobuild /tmp/pecl-fetch/swoole-"${SWOOLE_VERSION}".tgz \
    && cd "$(pecl config-get temp_dir)/swoole" \
    && phpize && ./configure --enable-openssl --disable-brotli --disable-zstd \
    && make -j$(nproc) && make install \
    && docker-php-ext-enable swoole \
    && pecl_fetch redis \
    && pecl install /tmp/pecl-fetch/redis.tgz \
    && docker-php-ext-enable redis \
    && pecl_fetch imagick-"${IMAGICK_VERSION}" \
    && pecl install /tmp/pecl-fetch/imagick-"${IMAGICK_VERSION}".tgz \
    && docker-php-ext-enable imagick \
    && pecl_fetch pcov \
    && pecl install /tmp/pecl-fetch/pcov.tgz \
    && docker-php-ext-enable pcov \
    && rm -rf /tmp/pecl-fetch \
    && printf 'pcov.enabled=0\npcov.directory=/var/www/html\npcov.exclude="~(vendor|/tests/)~"\npcov.initial.files=20000\n' > /usr/local/etc/php/conf.d/zz-pcov.ini \
    && printf 'session.upload_progress.enabled=0\n' > /usr/local/etc/php/conf.d/zz-semitexa-session.ini \
    && addgroup -g 1000 -S semitexa \
    && adduser -u 1000 -S -G semitexa -h /var/www/html semitexa

# pcntl, as a layer of its own so the Swoole build above stays cached: the
# queue workers catch docker stop's SIGTERM with it and finish the job in hand
# (QueueStopSignals) instead of dying in the middle of it.
RUN docker-php-ext-install pcntl

# bcmath and intl, a layer of their own for the same reason. The release's
# backward-compatibility gate (roave/backward-compatibility-check) will not
# install without both, and applications reach for them often enough — money
# arithmetic, locale-aware formatting and collation — that the image carries
# them (operator decision 2026-10-30). icu-data-full: Alpine's default ICU data
# holds English only, and intl then formats every other locale as English.
RUN apk add --no-cache icu-libs icu-data-full \
    && apk add --no-cache --virtual .intl-build icu-dev \
    && docker-php-ext-install bcmath intl \
    && apk del .intl-build

# Node, as a SEPARATE layer on purpose: it lands after the Swoole build above, so
# adding or changing it re-uses that cached layer instead of recompiling Swoole.
#
# It exists for the server/client render parity test in semitexa-ssr.
# semitexa-twig.js renders deferred slots in the browser while PHP Twig renders
# them on the server, and the only honest way to prove the two agree is to execute
# both on the same input. Without node the test SKIPS rather than fails, so a
# release gate would go green having never checked parity at all.
RUN apk add --no-cache nodejs

# A restrictive ImageMagick policy, as a layer of its own. The package ships
# the "open" one: every coder, delegate and path, no resource limits. An
# uploaded file decides its own format by its bytes, so an "image" can be an
# SVG, MVG or PostScript that reads local files, fetches URLs or runs a
# delegate (Ghostscript), or a huge one that eats the worker's memory.
# Only the raster formats media reads and writes are allowed. BMP2 and BMP3
# are coders of their own: ImageMagick reads the BMP most tools write as BMP3,
# and with BMP alone allowed such an upload was refused (preflight 2026-10-29).
RUN printf '%s\n' \
    '<policymap>' \
    '  <policy domain="resource" name="memory" value="256MiB"/>' \
    '  <policy domain="resource" name="map" value="512MiB"/>' \
    '  <policy domain="resource" name="disk" value="1GiB"/>' \
    '  <policy domain="resource" name="width" value="16KP"/>' \
    '  <policy domain="resource" name="height" value="16KP"/>' \
    '  <policy domain="resource" name="area" value="128MP"/>' \
    '  <policy domain="resource" name="time" value="60"/>' \
    '  <policy domain="delegate" rights="none" pattern="*"/>' \
    '  <policy domain="filter" rights="none" pattern="*"/>' \
    '  <policy domain="path" rights="none" pattern="@*"/>' \
    '  <policy domain="coder" rights="none" pattern="*"/>' \
    '  <policy domain="coder" rights="read|write" pattern="{JPEG,JPG,PNG,WEBP,GIF,HEIC,HEIF,AVIF,BMP,BMP2,BMP3}"/>' \
    '</policymap>' \
    > /etc/ImageMagick-7/policy.xml

WORKDIR /var/www/html

USER semitexa

CMD ["php", "server.php"]

# The site's image: the same PHP with the extensions built above, less what a
# request does not use (core's attribute CliOnly and its phpstan rule keep
# code to that): imagick draws in media:work, pcntl serves commands and the
# worker, pcov is for tests. An extension a project adds above comes along.
# No compiler, composer, git, ssh or node: a hole in the site finds no tools.
FROM cli AS http-parts
USER root
RUN mkdir -p /parts/usr/local/lib/php /parts/usr/local/etc/php \
    && cp -a /usr/local/lib/php/extensions /parts/usr/local/lib/php/ \
    && cp -a /usr/local/etc/php/conf.d /parts/usr/local/etc/php/ \
    && for name in imagick pcntl pcov; do \
        find /parts -name "$name.so" -delete -o -name "*-$name.ini" -delete; \
    done

# What a page may not do, asked of the kernel: a setting of PHP names functions,
# and Swoole starts programs by methods (Process::exec, Coroutine\System::exec).
# This library, loaded into php by LD_PRELOAD, works before the first line of PHP:
# - php and every fork of it are refused execve and execveat;
# - a fork, and so every worker, writes only in what this container has mounted
#   for writing, whichever way it names the file: a command that runs beside the
#   site can write in the project, and the site sees its processes (Landlock);
# - a fork loads no library: Pdo\Sqlite::loadExtension() is dl() by another name.
#   Nor does it make memory it has written one to be run, which is why OPcache's
#   JIT, if a project turns it on, stays off here.
# Nothing takes it off again. Forks go on, so the server has its workers. A shell
# in front of php (`sh -c "...; php server.php"`) is left alone.
RUN printf '%s\n' \
    '#include <errno.h>' \
    '#include <fcntl.h>' \
    '#include <pthread.h>' \
    '#include <stddef.h>' \
    '#include <stdio.h>' \
    '#include <string.h>' \
    '#include <unistd.h>' \
    '#include <linux/audit.h>' \
    '#include <linux/filter.h>' \
    '#include <linux/landlock.h>' \
    '#include <linux/seccomp.h>' \
    '#include <sys/mman.h>' \
    '#include <sys/prctl.h>' \
    '#include <sys/stat.h>' \
    '#include <sys/syscall.h>' \
    '#if defined(__x86_64__)' \
    '# define ARCH AUDIT_ARCH_X86_64' \
    '#elif defined(__aarch64__)' \
    '# define ARCH AUDIT_ARCH_AARCH64' \
    '#elif defined(__arm__)' \
    '# define ARCH AUDIT_ARCH_ARM' \
    '#else' \
    '# define ARCH 0' \
    '#endif' \
    '#ifndef __NR_mmap' \
    '# define __NR_mmap __NR_mmap2' \
    '#endif' \
    '#define CALL(field) BPF_STMT(BPF_LD | BPF_W | BPF_ABS, offsetof(struct seccomp_data, field))' \
    '#define WHEN(test, value, yes, no) BPF_JUMP(BPF_JMP | BPF_K | test, value, yes, no)' \
    '#define ANSWER(what) BPF_STMT(BPF_RET | BPF_K, what)' \
    'static int places = -1;' \
    'static int filter(struct sock_filter *rules, size_t bytes)' \
    '{' \
    '    struct sock_fprog program = { bytes / sizeof *rules, rules };' \
    '    return prctl(PR_SET_SECCOMP, SECCOMP_MODE_FILTER, &program);' \
    '}' \
    '/* Mountinfo writes a space, a tab, a newline and a backslash (92) as three octal digits after a backslash. */' \
    'static int may_be_written(char *path)' \
    '{' \
    '    char *to = path;' \
    '    for (const char *from = path; *from != 0; from++) {' \
    '        int escaped = *from == 92 && strspn(from + 1, "01234567") >= 3;' \
    '        *to++ = escaped ? (from[1] - 48) * 64 + (from[2] - 48) * 8 + from[3] - 48 : *from;' \
    '        if (escaped) from += 3;' \
    '    }' \
    '    *to = 0;' \
    '    size_t top = strcspn(path + 1, "/");' \
    '    return !(top == 4 && strncmp(path, "/proc", 5) == 0) && !(top == 3 && strncmp(path, "/sys", 4) == 0);' \
    '}' \
    'static void writable_places(void)' \
    '{' \
    '    const __u64 file = LANDLOCK_ACCESS_FS_WRITE_FILE | LANDLOCK_ACCESS_FS_TRUNCATE;' \
    '    const __u64 all = file | LANDLOCK_ACCESS_FS_REMOVE_DIR | LANDLOCK_ACCESS_FS_REMOVE_FILE | LANDLOCK_ACCESS_FS_MAKE_CHAR' \
    '        | LANDLOCK_ACCESS_FS_MAKE_DIR | LANDLOCK_ACCESS_FS_MAKE_REG | LANDLOCK_ACCESS_FS_MAKE_SOCK | LANDLOCK_ACCESS_FS_MAKE_FIFO' \
    '        | LANDLOCK_ACCESS_FS_MAKE_BLOCK | LANDLOCK_ACCESS_FS_MAKE_SYM | LANDLOCK_ACCESS_FS_REFER;' \
    '    long version = syscall(__NR_landlock_create_ruleset, NULL, 0, LANDLOCK_CREATE_RULESET_VERSION);' \
    '    /* Before the second version no file could be renamed into another directory. */' \
    '    const __u64 known = version > 2 ? all : all & ~LANDLOCK_ACCESS_FS_TRUNCATE;' \
    '    struct landlock_ruleset_attr asked = { .handled_access_fs = known };' \
    '    FILE *mounts = version > 1 ? fopen("/proc/self/mountinfo", "re") : NULL;' \
    '    if (mounts == NULL || (places = syscall(__NR_landlock_create_ruleset, &asked, sizeof asked, 0)) == -1)' \
    '        fputs("[Semitexa] this kernel has no Landlock (5.19 has): a page can write through a command that runs beside it\n", stderr);' \
    '    char line[4096], path[1024], mode[8];' \
    '    while (places != -1 && fgets(line, sizeof line, mounts) != NULL) {' \
    '        if (sscanf(line, "%*s %*s %*s %*s %1023s %7[^, ]", path, mode) != 2 || strcmp(mode, "rw") != 0) continue;' \
    '        if (!may_be_written(path)) continue;' \
    '        struct landlock_path_beneath_attr place = { .parent_fd = open(path, O_PATH | O_CLOEXEC) };' \
    '        struct stat is;' \
    '        if (place.parent_fd == -1) continue;' \
    '        place.allowed_access = fstat(place.parent_fd, &is) == 0 && S_ISDIR(is.st_mode) ? known : known & file;' \
    '        if (syscall(__NR_landlock_add_rule, places, LANDLOCK_RULE_PATH_BENEATH, &place, 0) != 0) perror(path);' \
    '        close(place.parent_fd);' \
    '    }' \
    '    if (mounts != NULL) fclose(mounts);' \
    '}' \
    'static void in_a_fork(void)' \
    '{' \
    '    static int done;' \
    '    if (done++) return;' \
    '    /* A file mapped to be run is a library: dlopen, by whatever name PHP gives it. One that asks to be */' \
    '    /* changed in place is mapped to be written, and made one to be run after. Compiled expressions (PCRE) */' \
    '    /* get memory of no file, for both from the start. */' \
    '    struct sock_filter rules[] = {' \
    '        CALL(nr), WHEN(BPF_JEQ, __NR_mprotect, 4, 0), WHEN(BPF_JEQ, __NR_pkey_mprotect, 3, 0), WHEN(BPF_JEQ, __NR_mmap, 0, 5),' \
    '        CALL(args[3]), WHEN(BPF_JSET, MAP_ANONYMOUS, 3, 0),' \
    '        CALL(args[2]), WHEN(BPF_JSET, PROT_EXEC, 0, 1),' \
    '        ANSWER(SECCOMP_RET_ERRNO | EPERM), ANSWER(SECCOMP_RET_ALLOW),' \
    '    };' \
    '    if ((places != -1 && syscall(__NR_landlock_restrict_self, places, 0) != 0) || filter(rules, sizeof rules) != 0)' \
    '        perror("[Semitexa] the kernel did not take the limits of a worker");' \
    '}' \
    '__attribute__((constructor)) static void guard(void)' \
    '{' \
    '    char self[256];' \
    '    ssize_t length = readlink("/proc/self/exe", self, sizeof self - 1);' \
    '    self[length > 0 ? length : 0] = 0;' \
    '    const char *name = strrchr(self, 47);' \
    '    if (name != NULL && strncmp(name + 1, "php", 3) != 0) return;' \
    '    /* A call by the numbers of another architecture (i386, x32) is refused whole. */' \
    '    struct sock_filter rules[] = {' \
    '        CALL(arch), WHEN(BPF_JEQ, ARCH, 0, 4),' \
    '        CALL(nr), WHEN(BPF_JGE, 0x40000000, 2, 0),' \
    '        WHEN(BPF_JEQ, __NR_execve, 1, 0), WHEN(BPF_JEQ, __NR_execveat, 0, 1),' \
    '        ANSWER(SECCOMP_RET_ERRNO | EPERM), ANSWER(SECCOMP_RET_ALLOW),' \
    '    };' \
    '    if (ARCH == 0 || prctl(PR_SET_NO_NEW_PRIVS, 1, 0, 0, 0) != 0 || filter(rules, sizeof rules) != 0) {' \
    '        fputs("[Semitexa] no filter for this processor or kernel: a page can still start a program by Swoole\n", stderr);' \
    '        return;' \
    '    }' \
    '    writable_places();' \
    '    pthread_atfork(NULL, NULL, in_a_fork);' \
    '}' \
    > /tmp/site-guard.c \
    && mkdir -p /parts/usr/local/lib/semitexa \
    && gcc -Os -Wall -Wextra -Werror -shared -fPIC -s -o /parts/usr/local/lib/semitexa/site-guard.so /tmp/site-guard.c \
    && printf 'disable_functions=exec,shell_exec,system,passthru,popen,proc_open,pcntl_exec,dl\nopcache.jit=disable\n' \
        > /parts/usr/local/etc/php/conf.d/zz-semitexa-site.ini

# The same release as `cli`: an extension loads only into the PHP it was built for.
FROM php:8.4.28-cli-alpine AS http
COPY --from=http-parts /parts/ /
# The libraries the extensions ask for, read from the files themselves, and
# the data intl formats every language with (as in `cli`).
RUN apk add --no-cache icu-data-full \
        $(scanelf --needed --nobanner --format '%n#p' --recursive /usr/local/lib/php/extensions \
            | tr ',' '\n' | sort -u \
            | awk 'system("[ -e /usr/local/lib/" $1 " ]") == 0 { next } { print "so:" $1 }') \
    && php -r 'exit(extension_loaded("swoole") && extension_loaded("pdo_mysql") && extension_loaded("intl") ? 0 : 1);' \
    && addgroup -g 1000 -S semitexa \
    && adduser -u 1000 -S -G semitexa -h /var/www/html semitexa
ENV LD_PRELOAD=/usr/local/lib/semitexa/site-guard.so
WORKDIR /var/www/html
USER semitexa
CMD ["php", "server.php"]

# Last, so a build that names no target is the full image, as it always was.
FROM cli

# PHP 8.4.28 在 LoongArch 上的编译记录

## 为什么源码编译

- Loongnix 23.3 的 dnf 源只有 PHP 8.3.31，没有 8.4。
- ALT Linux loongarch64 Sisyphus 有 `php8.4-8.4.28-alt1.loongarch64.rpm`，
  但解包后缺 `libmm.so.14` / `libxml2.so.16` 等依赖，这些库在 ALT 的 loongarch64 仓库里找不到。
- 所以从 php.net 下载 `php-8.4.28.tar.gz` 源码编译。

## 编译配置

```sh
./configure \
  --prefix=~/php84/install \
  --disable-all --enable-cli \
  --with-libxml --enable-dom \
  --enable-phar --enable-tokenizer \
  --enable-filter --with-openssl --with-iconv
make -j$(nproc) && make install
```

说明：PHPBench / Composer 需要 phar、iconv、tokenizer、filter、openssl、dom 扩展，
`--disable-all` 会把它们全禁掉，必须逐个加回来。

## 踩的坑及修复

### 1. `--disable-all` 导致 composer 跑不起来

- `phar` 缺失 → Composer 报 "PHP's phar extension is missing"。加 `--enable-phar`。
- `iconv`/`mbstring` 缺失 → Composer 报 "The iconv OR mbstring extension is required"。加 `--with-iconv`。

### 2. openssl 扩展编译失败

- configure 报 `Package requirements (openssl >= 1.1.1) were not met`。
- Loongnix 系统有 `libssl.so.3.0.12` 运行时库，但没有开发头文件（`openssl-devel`）。
- 从 dnf 下载 `openssl-devel` 解包到 `~/php84/usr`，修正 `*.pc` 文件里的 `prefix`：
  ```sh
  sed -i 's|^prefix=/usr$|prefix=/home/username/php84/usr|' ~/php84/usr/lib64/pkgconfig/*.pc
  export PKG_CONFIG_PATH=~/php84/usr/lib64/pkgconfig:$PKG_CONFIG_PATH
  export CFLAGS="-I/home/username/php84/usr/include"
  ```
- 链接时 `cannot find -lssl`：`openssl-devel` 包里只有符号链接 `libssl.so -> libssl.so.3.0.12`，
  真实 `.so.3.0.12` 在运行时包里。从系统路径建符号链接：
  ```sh
  cd ~/php84/usr/lib64
  ln -sf /usr/lib64/libssl.so.3.0.12 libssl.so.3.0.12
  ln -sf /usr/lib64/libcrypto.so.3.0.12 libcrypto.so.3.0.12
  ```
- 还需在 Makefile 的 `EXTRA_LIBS` 里加 `-L/home/username/php84/usr/lib64`。

### 3. loongarch64 上的 PHP 编译 bug（php_cli_server.c）

`php_cli_server.c:2517` 使用 `php_cli_server_master`，但该变量声明在 `#ifdef HAVE_FORK` 里，
而使用处在 `#if defined(HAVE_PRCTL) || defined(HAVE_PROCCTL)` 里。
loongarch64 上有 PRCTL 但没 FORK，导致 `php_cli_server_master undeclared`。

修复：把引用也包在 `#ifdef HAVE_FORK` 里：

```c
#ifdef HAVE_FORK
    if (getppid() != php_cli_server_master) {
        exit(1);
    }
#endif
```

### 4. 增量编译的陈旧 object

多次改 `./configure` 参数后必须 `make clean`，否则会出 `php_cli_server_master undeclared` 这类
假错误（实际是旧 .o 文件）。

### 5. Composer 依赖解析

- PHPBench 的 `phpunit/phpunit` 是 dev 依赖，需要 `ext-dom`/`ext-xml`/`ext-xmlwriter`。
- 用 `--no-dev --ignore-platform-reqs` 绕过（PHPBench 本体不需要 phpunit）：
  ```sh
  php composer.phar install --no-dev --ignore-platform-reqs
  ```

## 运行

```sh
cd ~/php84/phpbench-1.7.1
~/php84/install/bin/php bin/phpbench run benchmarks/ExampleBench.php --report=default
```

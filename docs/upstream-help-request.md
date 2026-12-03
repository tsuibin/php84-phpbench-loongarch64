# Upstream help request: intermittent SIGSEGV in a LoongArch64 IR JIT port

> Audience: PHP OPcache JIT maintainers / IR framework developers.
> This is **not a bug in upstream PHP** — LoongArch64 has no official IR JIT backend
> in php-src (only x86/x64 and aarch64). This report documents an out-of-tree port
> of the aarch64 backend to LoongArch64, the codegen bugs we found and fixed, and
> one remaining intermittent crash that we cannot localize further on our own.
> We are asking for guidance on the IR framework's stack-frame / exit-stub
> conventions, which are architecture-neutral but subtle.

---

## 1. Environment

- CPU: LoongArch64 (LP64D ABI), kernel 6.6.52
- PHP: 8.4.28, built from source, CLI, non-ZTS
- Build flags: `--disable-all --enable-cli --with-libxml --enable-dom --enable-phar
  --enable-tokenizer --enable-filter --with-openssl --with-iconv --enable-opcache`
- The IR JIT backend (`ir_loongarch64.dasc`, ~88 emit functions) was translated
  from upstream `ir_aarch64.dasc`. DynASM LoongArch64 target came from the
  OpenNJet/LuaJIT loongarch64 port (verified byte-identical encodings vs GNU `as`).

## 2. Symptom

With `opcache.jit=tracing` (or any config that actually compiles a trace), running
even a trivial PHP loop (`$s=0; for($i=0;$i<1000;$i++) $s+=$i;`) **intermittently**
SIGSEGVs. The same script/config sometimes runs to completion and prints the correct
result, but repeated runs crash with high probability (roughly 50%–100% depending on
script shape and length). `opcache.jit=off` is completely stable.

Key observation: **disabling ASLR (`setarch -R`) changes the crash rate only from
~83% to ~73%**, so address randomization is not the primary cause. It is a genuine
code-generation defect with an address-layout-dependent trigger.

## 3. Investigation method (fully reproducible)

1. Added a `JIT_DUMP_CODE` hook after `ir_emit_code()` to dump every compiled trace
   to a raw binary file.
2. Disassembled with `objdump -D -b binary -m loongarch64` (GNU binutils supports
   LoongArch64).
3. Captured cores with `coredumpctl dump`, inspected with gdb 16.3, and correlated
   the faulting PC / registers against the dumped instruction stream.
4. For each fix, rebuilt and ran 8–15 repetitions of four probe workloads
   (`sc`/`arith`/`cmp`/`switch`).

## 4. Codegen bugs found and fixed (each verified with core evidence)

These are deterministic porting errors; all four are fixed and committed out-of-tree.

**A. Calling convention used the zero register as the first integer parameter.**
`ir_call_conv_*` was copied verbatim from aarch64, leaving
`int_param_regs[0] = IR_REG_R0` and `int_ret_reg = IR_REG_R0`. On LoongArch64 `r0`
is hardwired to zero, so `ir_emit_load_params` generated `or r4, r0, r0`, zeroing the
incoming `execute_data`; `RSTORE(ZREG_FP)` then stored NULL into `r23`, causing
`ld.* ...,$r23,imm` NULL dereferences. Core evidence: `r23 = 0`, faulting
`ld.bu $a0, $s0(r23), 136`. Fixed by setting `int_param_regs = {R4..R11}` (LP64D
`a0-a7`). After the fix, core shows `r23` = valid `zend_execute_data`.

**B. 64-bit addresses truncated to 12 bits in `addi.d`.**
The DynASM LoongArch64 `&expr` action writes a raw byte (DASM_IMMV), so
`addi.d reg, r0, &addr` only encodes the low 12 bits of a 64-bit JIT address.
There were 43 such sites (guard / switch / tailcall / overflow branches). Core
evidence: jump targets like `li.d $t8, 216; jr $t8` (216 = low 12 bits) and
PC = `0x7f8`. Fixed by replacing all with
`ir_emit_load_imm_int(ctx, IR_ADDR, reg, (intptr_t)addr)`, which emits the full
`lu12i.w/ori/lu32i.d/lu52i.d` sequence.

**C. Same truncation in `ir_emit_exitgroup` for `&exit_addr`.**
That function has no `ctx` parameter, so we emit the 64-bit address load inline.
After the fix, exit-group jumps no longer target small negative constants.

**D. `IR_REGSET_PRESERVED` sign-extension bug.**
For LoongArch64 the mask used `(1<<22) | ... | (1<<31)`. `1<<31` is a signed int
with the sign bit set, so the whole expression is negative and sign-extends when
stored into the 64-bit `used_preserved_regs`, becoming `0xffffffffffc00000` —
marking **all FPRs (bits 32-63) as preserved**. This inflated the required stack
frame from 80 to 336 bytes. Instrumentation before/after:
`used_preserved_regs 0xffffffffffc00000 → 0xffc00000`, `frame 336 → 80`.
aarch64's mask tops out at `1<<28` and x64's at `1<<15`, so neither is affected.
Fixed by using `1ULL<<N` constants.

After A-D, the binary compiles, `opcache.jit=off` is stable, and the NULL-deref and
truncated-jump crashes are gone — but the **intermittent crash remains** (section 5).

## 5. Remaining unresolved crash (where we need upstream guidance)

A representative core (after A-C):

```
pc = 0x7fffdc0008a0   ra = 0x7fffdc000ba0
sp = 0x7ffffba5ff10   fp = 0
```

`0x8a0` is a valid standalone 176-byte trace block containing a pure epilogue:
`ld.d $fp,$sp,256 ... addi.d $sp,$sp,272; ret`. The faulting instruction is its
first `ld.d $fp,$sp,256`: `$sp+256` is past the mapped stack end (8 bytes over),
so the load SIGSEGVs. The jump into it comes from a guard in another trace:

```
270: lu12i.w $t8, -147456
274: ori     $t8, $t8, 0x8a0
278: lu32i.d $t8, 32767
27c: jr      $t8          ; -> 0x7fffdc0008a0
```

The guard sequence `slt; xor; addi.d` corresponds to the `IR_ULT` with constant-0
"always false" path in `ir_emit_guard_cmp_int`, which emits an unconditional jump
to the exit stub. The hypothesis is that the guard reaches the exit stub with `$sp`
not in the state the stub assumes (it expects a 272-byte frame already allocated).

### What we established about the IR framework

- `fixed_stack_frame_size` is clamped unconditionally in the backend:
  `ctx->stack_frame_size = ctx->fixed_stack_frame_size;`. For LoongArch64 this is
  `32*8 = 256` (aarch64 uses `16*8 = 128`). We set it generously and even tried
  384 — the crash signature did **not** change, so this constant does not determine
  the exit stub's stack layout.
- `IR_USE_FRAME_POINTER` (bit 11) is set for LoongArch64 in `zend_jit_init_ctx`
  (as it is for aarch64), but is cleared in `zend_jit_ir_compile` right after
  `ir_match()`:
  ```c
  #if !defined(IR_TARGET_AARCH64)
      ctx->flags &= ~IR_USE_FRAME_POINTER;
  #endif
  ```
  Only aarch64 is exempted, so LoongArch64's epilogue is emitted **sp-relative**
  rather than **fp-relative**. Adding the LoongArch64 exemption changed the symptom
  from a crash to a hang (see below), so this flag is involved but not a complete fix.
- Two more out-of-tree omissions surfaced when we added the FP exemption:
  1. `ir_patch.c` defines `ir_patch_code()` only for x86/x64 and aarch64; the
     public `ir_patch()` calls it unconditionally, so opcache.so had an undefined
     `ir_patch_code` symbol. When reached via `zend_jit_link_side_trace()`, glibc's
     lazy symbol resolution deadlocked in `__lll_lock_wait_private`. We implemented
     a correct LoongArch64 version (scan/rewrite the `lu12i.w/ori/lu32i.d/lu52i.d +
     jirl` address-load sequence).
  2. `ir_emit_exitgroup` uses `addi.d tmp, r0, 0` where aarch64 uses
     `adr tmp, <1>` to materialize the exit-point table base. We replaced it with
     an absolute-address load computed from `entry + 4`.

  Making all three changes (FP exemption + `ir_patch_code` + exitgroup table base)
  turned the crash into a **CPU-spinning hang in `execute_ex`** with the guard
  repeatedly calling `zend_jit_trace_exit(exit_num=512)`. Instrumentation showed
  that fixing the table base did **not** change `exit_num=512`, so we no longer
  believe that value is a table-base artifact — exit points are globally numbered
  and 512 may be legitimate. The real cause of the repeated deopt is still unknown.

### What we ruled out

- ASLR as primary cause (setarch -R barely changes the rate).
- A single "stable" config or workload subset: we exhaustively tested all 120
  four-digit `opcache.jit` configs. The 24 that appeared stable compiled **zero
  traces** (`ON_FIRST_EXEC` never fires under CLI) — false stability. The only
  config that truly compiles traces (`tracing`, T=5) always crashes. Short-running
  workloads that initially passed started crashing once we raised iteration counts
  or added a warmup loop. The crash is genuinely intermittent.

## 6. Questions for upstream

1. **Exit-stub stack-frame convention.** In `ir_emit_exitgroup` / the guard-exit
   path, what exact `$sp`/`$fp` state is a deopt exit stub entitled to assume on
   entry? Specifically, are exit stubs expected to use fp-relative addressing so
   that `ir_emit_call`'s register-save area (which moves `sp`) cannot invalidate
   the frame base? The `IR_USE_FRAME_POINTER` clearing after `ir_match()` for all
   non-aarch64 targets looks suspicious here — is that intentional, and what is
   the recommended handling for a new 64-bit target whose call-save area moves `sp`?

2. **`fixed_stack_frame_size` / overflow check.** The LoongArch64 port relaxed the
   `stack_frame_size > fixed_stack_frame_size` abort to `if (0 && ...)`. Besides
   restoring the abort, is there any other place where the fixed frame size is
   assumed (e.g., deopt stubs compiled with a different ctx), that would explain
   why changing the constant had no effect on the observed `sp+256` access?

3. **`ir_patch_code`.** Is a `zend_jit_link_side_trace()` call expected on a normal
   single-trace CLI run? We saw it triggered during JIT setup. Any guidance on the
   correct LoongArch64 patch semantics (we rewrite the address-load immediates in
   place) would be appreciated.

4. Is there any architecture-neutral invariant in the IR framework that a new
   64-bit port must preserve beyond the aarch64 backend's example — particularly
   around `IR_REG_FP` being simultaneously the frame-pointer register and a JIT
   global register (`ZREG_FP`)?

## 7. Current state of the port (for context)

- Source tree: compiles, `make install` succeeds, `opcache.jit=off` fully stable.
- Four confirmed fixes (A-D) are committed out-of-tree; the three speculative
  changes in section 5 were reverted to avoid shipping half-verified code.
- The intermittent crash with `opcache.jit=tracing` remains, so the port is **not**
  suitable for performance conclusions or production use.

We are happy to provide the full dump/core artifacts, the patched backend source,
or a minimal reproducer on request.

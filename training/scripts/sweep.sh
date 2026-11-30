#!/bin/zsh
# Preprocessing sweep on the writer split; selection by validation accuracy only.
cd "$(dirname "$0")/.."  # training/
for size in 32 48 64; do
  for bin in true false; do
    name="sweep-n${size}-$([ $bin = true ] && echo bin || echo gray)"
    [ -f "runs/$name/summary.json" ] && continue
    uv run python -m khcr.train --split writer --size $size --binarize $bin --epochs 30 --skip-test --name $name > "runs/$name.log" 2>&1
    echo "$name done: $(grep -A3 '"val"' runs/$name/summary.json | grep top1)"
  done
done

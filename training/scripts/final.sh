#!/bin/zsh
# Final runs with the preprocessing in configs/default.yaml, then evaluation and the model card.
set -e
cd "$(dirname "$0")/.."  # training/
OLD_MODEL="${OLD_MODEL:-$HOME/py/khcr/new classification w/20/HCR_20Epoch_LargerFilters_07_april.h5}"
OLD_DATA="${OLD_DATA:-$HOME/py/khcr/KHCR}"
run() {  # name split
  [ -f "runs/$1/summary.json" ] || uv run python -m khcr.train --split "$2" --name "$1" > "runs/$1.log" 2>&1
  echo "$1 trained"
}
run writer-final writer
uv run python -m khcr.evaluate --run runs/writer-final --baseline "$OLD_MODEL" --baseline-data "$OLD_DATA" > runs/writer-final-eval.log 2>&1
echo "writer-final evaluated"
run random-final random
uv run python -m khcr.evaluate --run runs/random-final > runs/random-final-eval.log 2>&1
for k in 1 2 3 4 5; do
  run fold$k fold$k
  uv run python -m khcr.evaluate --run runs/fold$k > runs/fold$k-eval.log 2>&1
done
uv run python -m khcr.report --final runs/writer-final --random runs/random-final \
  --folds runs/fold1 runs/fold2 runs/fold3 runs/fold4 runs/fold5 --sweep runs/sweep-n32-bin runs/sweep-n32-gray runs/sweep-n48-bin runs/sweep-n48-gray runs/sweep-n64-bin runs/sweep-n64-gray
echo "report written"

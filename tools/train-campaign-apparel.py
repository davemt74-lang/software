"""Rebuild the unmetered catalog apparel model from Zalando Fashion-MNIST."""
import argparse
import gzip
import json
from pathlib import Path

import numpy as np
from sklearn.neural_network import MLPClassifier


def dataset(directory, split):
    images = gzip.decompress((directory / f"{split}-images-idx3-ubyte.gz").read_bytes())
    labels = gzip.decompress((directory / f"{split}-labels-idx1-ubyte.gz").read_bytes())
    pixels = np.frombuffer(images, dtype=np.uint8, offset=16).reshape(-1, 14, 2, 14, 2)
    features = pixels.mean((2, 4), dtype=np.float32).reshape(-1, 196) / 255
    return features, np.frombuffer(labels, dtype=np.uint8, offset=8)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("dataset", type=Path, help="Fashion-MNIST data/fashion directory")
    parser.add_argument("output", type=Path)
    args = parser.parse_args()
    model = MLPClassifier(hidden_layer_sizes=(96,), max_iter=65, early_stopping=True,
                          random_state=73, batch_size=256)
    model.fit(*dataset(args.dataset, "train"))
    print(f"Held-out accuracy: {model.score(*dataset(args.dataset, 't10k')):.2%}")
    weights = {"labels": ["t-shirt", "trousers", "pullover", "dress", "coat",
                          "sandal", "shirt", "sneaker", "bag", "boot"]}
    for idx, (matrix, bias) in enumerate(zip(model.coefs_, model.intercepts_), start=1):
        weights[f"w{idx}"] = matrix.T.astype(float).round(6).tolist()
        weights[f"b{idx}"] = bias.astype(float).round(6).tolist()
    args.output.write_text(json.dumps(weights, separators=(",", ":")) + "\n")


if __name__ == "__main__":
    main()

"""Exercise the real shopping photograph with an independent pretrained vision model.

Rachel Michetti's CC0 coffee photograph (Pikolo Espresso Bar) is distributed
as skimage/data/coffee.png at scikit-image v0.21.0. The fixture is a JPEG copy.
The model is a CI probe; production uses the shopper's configured vision service.
"""
import gzip
import hashlib
import json
import os
import subprocess
from urllib.request import urlopen

import numpy as np
import onnxruntime as ort
from PIL import Image

url = ('https://media.githubusercontent.com/media/onnx/models/'
       'c5cae0f1942c8d7727372c7b1f6b485aa39e4421/'
       'validated/vision/classification/squeezenet/model/squeezenet1.1-7.onnx')
with urlopen(url, timeout=60) as response:
    weights = response.read(5_000_000)
assert hashlib.sha256(weights).hexdigest() == '1eeff551a67ae8d565ca33b572fc4b66e3ef357b0eb2863bb9ff47a918cc4088'
session = ort.InferenceSession(weights, providers=['CPUExecutionProvider'])
photo = Image.open('tests/fixtures/advertising-espresso.jpg').convert('RGB')
scale = 256 / min(photo.size)
photo = photo.resize(tuple(round(s * scale) for s in photo.size), Image.Resampling.BILINEAR)
x, y = [(n - 224) // 2 for n in photo.size]
pixels = np.asarray(photo.crop((x, y, x + 224, y + 224)), dtype='float32') / 255
pixels = (pixels - [0.485, 0.456, 0.406]) / [0.229, 0.224, 0.225]
scores = session.run(None, {session.get_inputs()[0].name: pixels.transpose(2, 0, 1)[None].astype('float32')})[0].reshape(-1)
labels = {504: 'coffee mug', 967: 'espresso', 968: 'cup'}
top = np.argsort(scores)[::-1][:5].tolist()
observations = [labels[i] for i in top if i in labels]
assert observations, f'Expected recognizable coffee or drinkware among top five ImageNet classes, got {top}'
keywords = list(dict.fromkeys(word for label in observations for word in (label, *label.split())))
print('Real-photo inference:', observations, 'top-five class IDs:', top, flush=True)
env = dict(os.environ, VP3_AD_PHOTO_MODEL_RUN='1', VP3_AD_PHOTO_OBSERVATION=json.dumps({
    'description': 'The photographed product is identified as ' + ', '.join(observations) + '.',
    'keywords': keywords,
}))
# Compare the uploaded shirt with a disjoint, labeled catalog gallery. Indices
# 0–99 (including the pictured item at index 4) are excluded from retrieval.
def fashion_file(name, expected_blob):
    revision = 'b2617bb6d3ffa2e429640350f613e3291e10b141'
    address = f'https://raw.githubusercontent.com/zalandoresearch/fashion-mnist/{revision}/data/fashion/{name}.gz'
    with urlopen(address, timeout=60) as response:
        data = response.read(5000000)
    assert hashlib.sha1(f'blob {len(data)}\0'.encode() + data).hexdigest() == expected_blob
    return gzip.decompress(data)

gallery = np.frombuffer(fashion_file('t10k-images-idx3-ubyte', '667844f10bb92ae415eddb04e718f3e702547007'), dtype=np.uint8, offset=16).reshape(-1,784)[100:]
classes = np.frombuffer(fashion_file('t10k-labels-idx1-ubyte', 'abdddb89d6563f90ab89baf2970f67a1ffb9ad10'), dtype=np.uint8, offset=8)[100:]
shirt = Image.open('tests/fixtures/advertising-shirt.jpg').convert('L').resize((28,28), Image.Resampling.LANCZOS)
distance = np.mean((gallery.astype('float32') - np.asarray(shirt).reshape(1,784)) ** 2, axis=1)
votes = np.bincount(classes[np.argsort(distance)[:7]], minlength=10)
assert np.argmax(votes) == 6, f'Expected a shirt from catalog neighbors, got {votes}'
env['VP3_AD_SHIRT_OBSERVATION'] = json.dumps({'description':'A shirt from the clothing catalog.', 'keywords':['shirt','clothing']})
print('Shirt photo matched against', len(gallery), 'other catalog images. Seven nearest votes:', votes, flush=True)
subprocess.run(['php', 'tests/ad-operations.php'], check=True, env=env)

"""Exercise the real shopping photograph with an independent pretrained vision model.

Rachel Michetti's CC0 coffee photograph (Pikolo Espresso Bar) is distributed
as skimage/data/coffee.png at scikit-image v0.21.0. The fixture is a JPEG copy.
The model is a CI probe; production uses the shopper's configured vision service.
"""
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
keywords = list(dict.fromkeys(['cup', *observations, *('coffee' for word in observations if word in ('coffee mug', 'espresso'))]))
print('Real-photo inference:', observations, 'top-five class IDs:', top, flush=True)
env = dict(os.environ, VP3_AD_PHOTO_OBSERVATION=json.dumps({
    'description': 'The photographed product is identified as ' + ', '.join(observations) + '.',
    'keywords': keywords,
}))
subprocess.run(['php', 'tests/advertising-campaigns-v1.php'], check=True, env=env)

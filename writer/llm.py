import os

MODEL = {"repo": "google/gemma-4-12B-it-qat-q4_0-gguf", "file": "gemma-4-12b-it-qat-q4_0.gguf"}


def load(path):
    from llama_cpp import Llama
    return Llama(path, n_ctx=int(os.environ.get("N_CTX", 10240)), n_threads=os.cpu_count(), verbose=False)

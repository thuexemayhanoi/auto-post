import sys,time,json,os,resource
from llama_cpp import Llama
f=sys.argv[1]
t=time.time(); m=Llama(f,n_ctx=4096,n_threads=4,verbose=False,seed=1); load=time.time()-t
sysm="Bạn là biên tập viên tiếng Việt của một cửa hàng cho thuê xe máy ở Hà Nội. Viết tự nhiên, cụ thể, không lan man. Chỉ dùng số liệu trong DỮ LIỆU. Không bịa giá, luật, số điện thoại hay cam kết."
u="""DỮ LIỆU: Honda Wave 150.000đ/ngày, 700.000đ/tuần, 900.000-1.200.000đ/tháng, cọc 2-3 triệu. Honda Vision 200.000đ/ngày, 1.000.000đ/tuần, 1.800.000-2.000.000đ/tháng, cọc 4-5 triệu. Giá là giá tham khảo. Giá tuần và tháng chỉ áp dụng đi trong thành phố.
Tiêu đề bài: Thuê xe máy Hà Nội theo tháng nên chọn Wave hay Vision?
Viết mục H2 "Nên chọn Wave hay Vision khi thuê theo tháng?" gồm 2 đoạn văn HTML <p>, tổng khoảng 150 từ. Chỉ trả về HTML, không giải thích."""
if 'qwen' in f:  # tắt suy luận: mở sẵn khối think rỗng
    p=f"<|im_start|>system\n{sysm}<|im_end|>\n<|im_start|>user\n{u}<|im_end|>\n<|im_start|>assistant\n<think>\n\n</think>\n\n"
    gen=m.create_completion(p,max_tokens=380,temperature=0.6,stream=True,stop=["<|im_end|>"]); k=lambda c:c['choices'][0]['text']
else:
    gen=m.create_chat_completion([{"role":"system","content":sysm},{"role":"user","content":u}],max_tokens=380,temperature=0.6,stream=True); k=lambda c:c['choices'][0]['delta'].get('content') or ''
t=time.time(); first=None; n=0; out=''
for c in gen:
    s=k(c)
    if s:
        first=first or time.time(); n+=1; out+=s
e=time.time()
print(f"=== {os.path.basename(f)} load={load:.0f}s prompt={first-t:.0f}s tokens={n} speed={(n-1)/(e-first):.1f} tok/s words={len(out.split())} RAM={resource.getrusage(resource.RUSAGE_SELF).ru_maxrss/1e6:.1f}GB\n{out}\n")

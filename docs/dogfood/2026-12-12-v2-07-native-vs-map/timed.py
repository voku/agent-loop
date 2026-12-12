import resource,subprocess,sys,time
t=time.time(); p=subprocess.run(sys.argv[1:]); dt=time.time()-t
r=resource.getrusage(resource.RUSAGE_CHILDREN)
print(f"TIMED rc={p.returncode} wall={dt:.2f}s maxrss_largest_child={r.ru_maxrss/1024:.0f}MB",file=sys.stderr)
sys.exit(p.returncode)
